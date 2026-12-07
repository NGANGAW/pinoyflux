#include <Wire.h>
#include <SPI.h>
#include <SD.h>
#include <RTClib.h>
#include <avr/sleep.h>
#include <avr/pgmspace.h>
#include "SensorsActuators.h"

#define ENABLE_DEBUG_LOG 0
#if ENABLE_DEBUG_LOG
  #define LOG_MSG(msg) Serial.println(F(msg))
#else
  #define LOG_MSG(msg) ((void)0)
#endif

// #define SET_RTC_NOW

// ============================================================================
// Hardware Configuration, Timing & Thresholds
// ============================================================================

namespace Pins {
  constexpr uint8_t WAKE      = 2;
  constexpr uint8_t FAN_PWM   = 3;   // Timer 2 PWM -> IRLZ44N gate (12 V fan)
  constexpr uint8_t PMS_RX    = 4;
  constexpr uint8_t PMS_TX    = A6;  // Unconnected placeholder for SoftwareSerial
  constexpr uint8_t BUZZER    = 5;
  constexpr uint8_t SGP_PWR   = 6;
  constexpr uint8_t PMS_PWR   = 7;
  constexpr uint8_t DHT_PWR   = 8;
  constexpr uint8_t DHT_DATA  = 9;
  constexpr uint8_t SD_CS     = 10;
  constexpr uint8_t SPI_MOSI  = 11;
  constexpr uint8_t SPI_MISO  = 12;
  constexpr uint8_t SPI_SCK   = 13;
  constexpr uint8_t SD_PWR    = A0;
  constexpr uint8_t LED_RED   = A1;
  constexpr uint8_t LED_GREEN = A3;
}

namespace Timing {
  constexpr unsigned long SAMPLE_INTERVAL_MS = 180000UL;
  constexpr unsigned long SENSOR_WARMUP_MS   = 30000UL;
  constexpr unsigned long ALARM_WARMUP_MS    = SENSOR_WARMUP_MS;
  constexpr unsigned long FLUSH_TIMEOUT_MS   = 20000UL;
  constexpr unsigned long ALARM_HOLD_MS      = 10000UL;
  constexpr unsigned long LIVE_STATUS_MS     = 5000UL;
  constexpr unsigned long ACK_TIMEOUT_MS     = 10000UL;
  constexpr unsigned long RETRY_ONLINE_MS    = 300UL;
  constexpr unsigned long RETRY_OFFLINE_MS   = 10000UL;
  constexpr unsigned long SD_BOOT_DELAY_MS   = 300UL;
  constexpr unsigned long ALARM_POLL_MS      = 1000UL;
  constexpr unsigned long NAP_RETRY_MS       = 1000UL;
  constexpr unsigned long WAKE_RELEASE_MS    = 1000UL;
  constexpr unsigned long BEEP_ON_MS         = 300UL;
  constexpr unsigned long BEEP_OFF_MS        = 700UL;
  constexpr unsigned long BOOT_BEEP_MS       = 150UL;
  constexpr unsigned long TEST_BEEP_MS       = 400UL;
  constexpr unsigned long MIN_NAP_SECS       = 5UL;
}

namespace Limits {
  // Danger trigger & hysteresis clear thresholds
  constexpr uint16_t PM1_DANGER   = 35,   PM1_CLEAR   = 32;
  constexpr uint16_t PM25_DANGER  = 55,   PM25_CLEAR  = 50;
  constexpr uint16_t PM10_DANGER  = 150,  PM10_CLEAR  = 135;
  constexpr uint16_t ECO2_DANGER  = 2000, ECO2_CLEAR  = 1800;
  constexpr uint16_t TVOC_DANGER  = 2200, TVOC_CLEAR  = 1980;
  constexpr int16_t  TEMP_DANGER  = 350,  TEMP_CLEAR  = 340;
  constexpr int16_t  HUM_DANGER   = 850,  HUM_CLEAR   = 820;

  // Warning thresholds (yellow LED, medium fan; matched to dashboard)
  constexpr uint16_t PM1_WARN     = 25;
  constexpr uint16_t PM25_WARN    = 35;
  constexpr uint16_t PM10_WARN    = 100;
  constexpr uint16_t ECO2_WARN    = 1000;
  constexpr uint16_t TVOC_WARN    = 660;
  constexpr int16_t  TEMP_WARN    = 300;
  constexpr int16_t  HUM_WARN     = 700;

  constexpr bool LED_COMMON_ANODE = false;
}

const char FILE_PENDING_P[] PROGMEM = "PENDING.CSV";
const char FILE_SYNC_P[]    PROGMEM = "SYNC.TXT";

// ============================================================================
// System State & Mode Definitions
// ============================================================================

enum SystemMode : uint8_t {
  AUTO,
  MAINTENANCE,
  SLEEP
};

enum SyncState : uint8_t {
  SYNC_IDLE,
  SYNC_WAIT_LIVE,
  SYNC_WAIT_BACKLOG
};

struct StorageState {
  bool ready          = false;
  bool bootPending    = false;
  bool hasBacklog     = false;
  unsigned long bootStartMs = 0;
  uint32_t syncOffset = 0;
  uint32_t nextOffset = 0;
  uint8_t unsavedAcks = 0;
};

struct EspLinkState {
  SyncState syncState         = SYNC_IDLE;
  bool isOnline               = false;
  unsigned long ackStartMs    = 0;
  unsigned long lastBacklogMs = 0;
  bool immediateBacklogTry    = false;
  char pendingTs[20]          = {0};
  Reading pendingReading      = {
    VAL_NA_U16, VAL_NA_U16, VAL_NA_U16, VAL_NA_U16, VAL_NA_U16, VAL_NA_I16, VAL_NA_I16
  };
  char rxBuf[28]              = {0};
  uint8_t rxLen               = 0;
};

struct AutoCycleState {
  unsigned long startMs       = 0;
  unsigned long warmStartMs   = 0;
  unsigned long flushStartMs  = 0;
  unsigned long holdStartMs   = 0;
  unsigned long napRetryStart = 0;
  bool sampled                = false;
  bool flushAttempted         = false;
  bool holdActive             = false;
  bool napRetryWaiting        = false;
  FanLevel fan                = FAN_MEDIUM;
  LedColor led                = LED_OFF;
};

struct AlarmState {
  uint8_t mask                = 0;
  unsigned long lastCheckMs   = 0;
  unsigned long lastToggleMs  = 0;
  unsigned long pulseStartMs  = 0;
  unsigned long pulseLengthMs = 0;
  bool buzzerOn               = false;
  bool pulseActive            = false;
};

struct MaintenanceState {
  bool buzzerOn              = false;
  FanLevel fan               = FAN_OFF;
  LedColor led               = LED_OFF;
  unsigned long lastReportMs = 0;
};

// ============================================================================
// Hardware Drivers & Global State Instances
// ============================================================================

SensorHub sensors(
  Pins::PMS_RX, Pins::PMS_TX,
  Pins::PMS_PWR, Pins::SGP_PWR,
  Pins::DHT_PWR, Pins::DHT_DATA
);
RTC_DS3231 rtc;
Outputs outputs(Pins::FAN_PWM, Pins::LED_RED, Pins::LED_GREEN, Limits::LED_COMMON_ANODE);

SystemMode currentMode  = AUTO;
bool sleepIsNap         = false;
bool rtcReady           = false;
volatile bool wakeFired = false;

StorageState     storage;
EspLinkState     espLink;
AutoCycleState   autoCycle;
AlarmState       alarmCtrl;
MaintenanceState maintCtrl;

// ============================================================================
// Utility & Telemetry Formatting
// ============================================================================

template <typename T>
bool exceedsThreshold(T val, T naVal, T dangerLim, T clearLim, uint8_t bitMask) {
  if (val == naVal) return false;
  const T activeLimit = (alarmCtrl.mask & bitMask) ? clearLim : dangerLim;
  return val >= activeLimit;
}

template <typename T>
bool atOrAbove(T val, T naVal, T limit) {
  return (val != naVal) && (val >= limit);
}

void writeTwoDigits(char *dst, uint8_t value) {
  dst[0] = static_cast<char>('0' + (value / 10));
  dst[1] = static_cast<char>('0' + (value % 10));
}

void formatIsoTimestamp(char *outBuf, const DateTime &dt) {
  const uint16_t year = dt.year();
  writeTwoDigits(outBuf + 0,  year / 100);
  writeTwoDigits(outBuf + 2,  year % 100);
  outBuf[4] = '-';
  writeTwoDigits(outBuf + 5,  dt.month());
  outBuf[7] = '-';
  writeTwoDigits(outBuf + 8,  dt.day());
  outBuf[10] = 'T';
  writeTwoDigits(outBuf + 11, dt.hour());
  outBuf[13] = ':';
  writeTwoDigits(outBuf + 14, dt.minute());
  outBuf[16] = ':';
  writeTwoDigits(outBuf + 17, dt.second());
  outBuf[19] = '\0';
}

void transmitOutputsStatus() {
  outputs.printStatus(Serial);
}

void transmitAutoTelemetry() {
  Serial.print(F("~A,"));
  Serial.write(alarmCtrl.mask ? '1' : '0');
  Serial.write(',');
  Serial.print(alarmCtrl.mask);
  Serial.write(',');
  SensorHub::printReading(Serial, sensors.getReading());
  Serial.println();
}

void transmitMaintTelemetry() {
  Serial.print(F("~M,"));
  Serial.print(maintCtrl.buzzerOn ? 1 : 0);
  Serial.write(',');
  Serial.println(sensors.getPowerMask());
}

void announceCurrentMode() {
  switch (currentMode) {
    case AUTO:
      Serial.println(F("!A"));
      transmitOutputsStatus();
      break;

    case MAINTENANCE:
      Serial.println(F("!M"));
      transmitOutputsStatus();
      break;

    case SLEEP:
      break;
  }
}

// ============================================================================
// Non-Blocking SD Card & Backlog Storage
// ============================================================================

File openProgmemFile(const char *progmemName, uint8_t openFlags) {
  char nameBuf[13];
  strcpy_P(nameBuf, progmemName);
  return SD.open(nameBuf, openFlags);
}

void removeProgmemFile(const char *progmemName) {
  char nameBuf[13];
  strcpy_P(nameBuf, progmemName);
  SD.remove(nameBuf);
}

bool existsProgmemFile(const char *progmemName) {
  char nameBuf[13];
  strcpy_P(nameBuf, progmemName);
  return SD.exists(nameBuf);
}

void resetBacklogFiles() {
  removeProgmemFile(FILE_PENDING_P);
  removeProgmemFile(FILE_SYNC_P);
  storage.syncOffset  = 0;
  storage.unsavedAcks = 0;
  storage.hasBacklog  = false;
}

void restoreSyncState() {
  storage.syncOffset = 0;
  storage.hasBacklog = false;

  File syncFile = openProgmemFile(FILE_SYNC_P, FILE_READ);
  if (syncFile) {
    while (syncFile.available()) {
      char ch = syncFile.read();
      if (ch >= '0' && ch <= '9') {
        storage.syncOffset = storage.syncOffset * 10UL + static_cast<uint32_t>(ch - '0');
      } else {
        break;
      }
    }
    syncFile.close();
  }

  if (existsProgmemFile(FILE_PENDING_P)) {
    File pendingFile = openProgmemFile(FILE_PENDING_P, FILE_READ);
    if (pendingFile) {
      const uint32_t fileSize = pendingFile.size();
      pendingFile.close();

      if (storage.syncOffset > fileSize) {
        storage.syncOffset = 0;
      }
      if (fileSize > storage.syncOffset) {
        storage.hasBacklog = true;
      } else {
        resetBacklogFiles();
      }
    }
  } else {
    removeProgmemFile(FILE_SYNC_P);
    storage.syncOffset = 0;
  }
}

void beginSdPowerUp(unsigned long now) {
  digitalWrite(Pins::SD_PWR, LOW);
  storage.ready       = false;
  storage.bootPending = true;
  storage.bootStartMs = now;
}

void serviceSdBoot(unsigned long now) {
  if (!storage.bootPending) return;
  if (now - storage.bootStartMs < Timing::SD_BOOT_DELAY_MS) return;

  storage.bootPending = false;
  storage.ready = SD.begin(Pins::SD_CS);
  if (storage.ready) {
    restoreSyncState();
  }
}

void persistSyncOffset() {
  removeProgmemFile(FILE_SYNC_P);
  File syncFile = openProgmemFile(FILE_SYNC_P, FILE_WRITE);
  if (syncFile) {
    syncFile.print(storage.syncOffset);
    syncFile.close();
  }
  storage.unsavedAcks = 0;
}

bool appendRecordToSd(const char *timestamp, const Reading &reading) {
  if (!storage.ready) return false;

  File pendingFile = openProgmemFile(FILE_PENDING_P, FILE_WRITE);
  if (!pendingFile) {
    storage.ready = false;
    return false;
  }

  pendingFile.print(timestamp);
  pendingFile.write(',');
  SensorHub::printReading(pendingFile, reading);
  pendingFile.write('\n');
  pendingFile.close();

  storage.hasBacklog = true;
  return true;
}

void storeOfflineRecord(const char *timestamp, const Reading &reading) {
  if (appendRecordToSd(timestamp, reading)) {
    LOG_MSG("Saved to SD");
  } else {
    LOG_MSG("SD ERROR");
  }
}

// ============================================================================
// Alarm, Buzzer & Output Actuators
// ============================================================================

void setBuzzerPin(bool active) {
  digitalWrite(Pins::BUZZER, active ? HIGH : LOW);
  alarmCtrl.buzzerOn = active;
}

void triggerBuzzerPulse(unsigned long now, unsigned long durationMs) {
  setBuzzerPin(true);
  alarmCtrl.pulseActive   = true;
  alarmCtrl.pulseStartMs  = now;
  alarmCtrl.pulseLengthMs = durationMs;
}

void cancelBuzzerPulse() {
  alarmCtrl.pulseActive = false;
  setBuzzerPin(false);
}

void evaluateAlarms(unsigned long now, bool forceCheck) {
  if (currentMode != AUTO) return;
  if (!forceCheck && (now - alarmCtrl.lastCheckMs < Timing::ALARM_POLL_MS)) return;

  alarmCtrl.lastCheckMs = now;

  uint8_t nextMask = 0;
  if (now - autoCycle.warmStartMs >= Timing::ALARM_WARMUP_MS) {
    const Reading &r = sensors.getReading();
    if (exceedsThreshold(r.pm1,    VAL_NA_U16, Limits::PM1_DANGER,  Limits::PM1_CLEAR,  0x01)) nextMask |= 0x01;
    if (exceedsThreshold(r.pm25,   VAL_NA_U16, Limits::PM25_DANGER, Limits::PM25_CLEAR, 0x02)) nextMask |= 0x02;
    if (exceedsThreshold(r.pm10,   VAL_NA_U16, Limits::PM10_DANGER, Limits::PM10_CLEAR, 0x04)) nextMask |= 0x04;
    if (exceedsThreshold(r.eco2,   VAL_NA_U16, Limits::ECO2_DANGER, Limits::ECO2_CLEAR, 0x08)) nextMask |= 0x08;
    if (exceedsThreshold(r.tvoc,   VAL_NA_U16, Limits::TVOC_DANGER, Limits::TVOC_CLEAR, 0x10)) nextMask |= 0x10;
    if (exceedsThreshold(r.temp10, VAL_NA_I16, Limits::TEMP_DANGER, Limits::TEMP_CLEAR, 0x20)) nextMask |= 0x20;
    if (exceedsThreshold(r.hum10,  VAL_NA_I16, Limits::HUM_DANGER,  Limits::HUM_CLEAR,  0x40)) nextMask |= 0x40;
  }
  alarmCtrl.mask = nextMask;
}

void serviceBuzzer(unsigned long now) {
  if (alarmCtrl.pulseActive) {
    if (now - alarmCtrl.pulseStartMs < alarmCtrl.pulseLengthMs) return;
    cancelBuzzerPulse();
  }

  switch (currentMode) {
    case MAINTENANCE:
      if (maintCtrl.buzzerOn != alarmCtrl.buzzerOn) {
        setBuzzerPin(maintCtrl.buzzerOn);
      }
      break;

    case AUTO:
      if (alarmCtrl.mask == 0) {
        if (alarmCtrl.buzzerOn) setBuzzerPin(false);
      } else {
        const unsigned long phaseLimit = alarmCtrl.buzzerOn ? Timing::BEEP_ON_MS : Timing::BEEP_OFF_MS;
        if (now - alarmCtrl.lastToggleMs >= phaseLimit) {
          setBuzzerPin(!alarmCtrl.buzzerOn);
          alarmCtrl.lastToggleMs = now;
        }
      }
      break;

    case SLEEP:
      if (alarmCtrl.buzzerOn) setBuzzerPin(false);
      break;
  }
}

void selectAutoOutputs() {
  const Reading &r = sensors.getReading();

  const bool airWarn =
    atOrAbove(r.pm1,  VAL_NA_U16, Limits::PM1_WARN)  ||
    atOrAbove(r.pm25, VAL_NA_U16, Limits::PM25_WARN) ||
    atOrAbove(r.pm10, VAL_NA_U16, Limits::PM10_WARN) ||
    atOrAbove(r.eco2, VAL_NA_U16, Limits::ECO2_WARN) ||
    atOrAbove(r.tvoc, VAL_NA_U16, Limits::TVOC_WARN);

  const bool envWarn =
    atOrAbove(r.temp10, VAL_NA_I16, Limits::TEMP_WARN) ||
    atOrAbove(r.hum10,  VAL_NA_I16, Limits::HUM_WARN);

  const bool hasAnyData =
    (r.pm1    != VAL_NA_U16) || (r.pm25 != VAL_NA_U16) || (r.pm10 != VAL_NA_U16) ||
    (r.eco2   != VAL_NA_U16) || (r.tvoc != VAL_NA_U16) ||
    (r.temp10 != VAL_NA_I16) || (r.hum10 != VAL_NA_I16);

  if (alarmCtrl.mask != 0) {
    autoCycle.fan = FAN_FAST;
    autoCycle.led = LED_RED;
  } else if (airWarn) {
    autoCycle.fan = FAN_MEDIUM;
    autoCycle.led = LED_YELLOW;
  } else if (envWarn) {
    autoCycle.fan = FAN_SLOW;
    autoCycle.led = LED_YELLOW;
  } else if (hasAnyData) {
    autoCycle.fan = FAN_SLOW;
    autoCycle.led = LED_GREEN;
  } else {
    autoCycle.fan = FAN_MEDIUM;
    autoCycle.led = LED_OFF;
  }
}

void serviceOutputs(unsigned long now) {
  FanLevel targetFan = FAN_OFF;
  LedColor targetLed = LED_OFF;

  switch (currentMode) {
    case AUTO:
      targetFan = (alarmCtrl.mask != 0) ? FAN_FAST : autoCycle.fan;
      targetLed = autoCycle.led;
      break;

    case MAINTENANCE:
      targetFan = maintCtrl.fan;
      targetLed = maintCtrl.led;
      break;

    case SLEEP:
      if (sleepIsNap) {
        targetFan = autoCycle.fan;
        targetLed = autoCycle.led;
      }
      break;
  }

  outputs.setFan(targetFan);
  outputs.setLed(targetLed);
  outputs.update(now);

  if (outputs.takeChanged()) {
    transmitOutputsStatus();
  }
}

// ============================================================================
// Data Logging & ESP Backlog Synchronization
// ============================================================================

void dispatchCurrentReading(unsigned long now) {
  char timestamp[20];
  formatIsoTimestamp(timestamp, rtc.now());
  const Reading &current = sensors.getReading();

  if (storage.hasBacklog || espLink.syncState == SYNC_WAIT_BACKLOG) {
    storeOfflineRecord(timestamp, current);
    return;
  }

  memcpy(espLink.pendingTs, timestamp, sizeof(espLink.pendingTs));
  espLink.pendingReading = current;

  Serial.write('$');
  Serial.print(espLink.pendingTs);
  Serial.write(',');
  SensorHub::printReading(Serial, espLink.pendingReading);
  Serial.println();

  espLink.syncState  = SYNC_WAIT_LIVE;
  espLink.ackStartMs = now;
}

void dispatchNextBacklogRecord(unsigned long now) {
  if (!storage.ready) return;

  File pendingFile = openProgmemFile(FILE_PENDING_P, FILE_READ);
  if (!pendingFile) {
    resetBacklogFiles();
    return;
  }

  if (storage.syncOffset >= pendingFile.size()) {
    pendingFile.close();
    resetBacklogFiles();
    return;
  }

  pendingFile.seek(storage.syncOffset);
  uint8_t charCount  = 0;
  uint8_t commaCount = 0;
  char sepAt19       = '\0';

  while (pendingFile.available()) {
    const int ch = pendingFile.read();
    if (ch == '\n') break;
    if (ch == '\r') continue;

    if (charCount < 19) {
      espLink.pendingTs[charCount] = static_cast<char>(ch);
    } else if (charCount == 19) {
      sepAt19 = static_cast<char>(ch);
    }

    if (ch == ',') commaCount++;
    if (charCount < 255) charCount++;
  }

  storage.nextOffset = pendingFile.position();

  if (charCount < 20 || sepAt19 != ',' || commaCount != 7) {
    pendingFile.close();
    storage.syncOffset = storage.nextOffset;
    return;
  }
  espLink.pendingTs[19] = '\0';

  pendingFile.seek(storage.syncOffset);
  Serial.write('$');
  while (pendingFile.available()) {
    const int ch = pendingFile.read();
    if (ch == '\n') break;
    if (ch != '\r') Serial.write(static_cast<uint8_t>(ch));
  }
  Serial.println();
  pendingFile.close();

  espLink.syncState  = SYNC_WAIT_BACKLOG;
  espLink.ackStartMs = now;
}

void resolveSyncAttempt(bool acknowledged, unsigned long now) {
  switch (espLink.syncState) {
    case SYNC_WAIT_LIVE:
      if (acknowledged) {
        espLink.isOnline = true;
      } else {
        espLink.isOnline         = false;
        autoCycle.flushAttempted = true;
        storeOfflineRecord(espLink.pendingTs, espLink.pendingReading);
      }
      break;

    case SYNC_WAIT_BACKLOG:
      if (acknowledged) {
        espLink.isOnline   = true;
        storage.syncOffset = storage.nextOffset;
        if (++storage.unsavedAcks >= 5) {
          persistSyncOffset();
        }
      } else {
        espLink.isOnline = false;
      }
      espLink.lastBacklogMs = now;
      break;

    case SYNC_IDLE:
      break;
  }

  espLink.syncState = SYNC_IDLE;
}

// ============================================================================
// AUTO Cycle & Mode Transitions
// ============================================================================

void beginAutoCycle(unsigned long now) {
  autoCycle.startMs        = now;
  autoCycle.warmStartMs    = now;
  autoCycle.sampled        = false;
  autoCycle.flushAttempted = false;
  autoCycle.holdActive     = false;
}

bool advanceAutoCycle(unsigned long now) {
  if (!autoCycle.sampled) {
    if (espLink.syncState == SYNC_IDLE && (now - autoCycle.startMs >= Timing::SENSOR_WARMUP_MS)) {
      sensors.readDht();
      evaluateAlarms(now, true);
      selectAutoOutputs();

      autoCycle.sampled           = true;
      autoCycle.flushStartMs      = now;
      autoCycle.flushAttempted    = false;
      espLink.immediateBacklogTry = true;

      transmitAutoTelemetry();
      transmitOutputsStatus();
      dispatchCurrentReading(now);
    }
    return false;
  }

  const bool flushComplete =
    (espLink.syncState == SYNC_IDLE) &&
    (!storage.hasBacklog ||
     (autoCycle.flushAttempted && !espLink.isOnline) ||
     (now - autoCycle.flushStartMs >= Timing::FLUSH_TIMEOUT_MS));

  if (!flushComplete) return false;

  if (alarmCtrl.mask != 0) {
    if (!autoCycle.holdActive) {
      autoCycle.holdActive  = true;
      autoCycle.holdStartMs = now;
    }
    if (now - autoCycle.holdStartMs < Timing::ALARM_HOLD_MS) {
      return false;
    }
  }

  return true;
}

void setSystemMode(SystemMode targetMode) {
  if (targetMode == SLEEP) {
    sleepIsNap  = false;
    currentMode = SLEEP;
    return;
  }

  if (targetMode != currentMode) {
    currentMode            = targetMode;
    maintCtrl.buzzerOn     = false;
    maintCtrl.fan          = FAN_OFF;
    maintCtrl.led          = LED_OFF;
    maintCtrl.lastReportMs = 0;
    alarmCtrl.mask         = 0;
    cancelBuzzerPulse();

    switch (targetMode) {
      case AUTO: {
        const unsigned long now = millis();
        sensors.powerOnAll();
        sensors.clearReadings();
        autoCycle.fan = FAN_MEDIUM;
        autoCycle.led = LED_OFF;
        beginAutoCycle(now);
        break;
      }

      case MAINTENANCE:
        sensors.powerOffAll();
        break;

      case SLEEP:
        break;
    }
  }

  announceCurrentMode();
}

// ============================================================================
// ESP-01S Serial Command Parser
// ============================================================================

void executeCommand(const char *cmd) {
  switch (cmd[0]) {
    case 'A':
      setSystemMode(AUTO);
      break;

    case 'M':
      setSystemMode(MAINTENANCE);
      break;

    case 'S':
      setSystemMode(SLEEP);
      break;

    case 'B':
      if (currentMode == MAINTENANCE) {
        maintCtrl.buzzerOn = (cmd[1] == '1');
        transmitMaintTelemetry();
      }
      break;

    case 'W':
      if (currentMode == MAINTENANCE) {
        sensors.applyPower((cmd[1] - '0') & 0x07);
        transmitMaintTelemetry();
      }
      break;

    case 'F':
      if (currentMode == MAINTENANCE) {
        const uint8_t level = static_cast<uint8_t>(cmd[1] - '0');
        if (level <= 3) {
          maintCtrl.fan = static_cast<FanLevel>(level);
        }
      }
      break;

    case 'L':
      if (currentMode == MAINTENANCE) {
        switch (cmd[1]) {
          case 'O': maintCtrl.led = LED_OFF;    break;
          case 'G': maintCtrl.led = LED_GREEN;  break;
          case 'Y': maintCtrl.led = LED_YELLOW; break;
          case 'R': maintCtrl.led = LED_RED;    break;
          case 'B': maintCtrl.led = LED_MAINT;  break;
        }
      }
      break;

    case 'T':
      if (currentMode == MAINTENANCE) {
        triggerBuzzerPulse(millis(), Timing::TEST_BEEP_MS);
      }
      break;

    case 'R':
      if (currentMode == MAINTENANCE) {
        sensors.startCheck(cmd[1] ? cmd[1] : 'A');
      }
      break;
  }
}

void processSerialLine(char *line) {
  if (line[0] == '>') {
    executeCommand(line + 1);
    return;
  }

  bool ackOk = false;
  const char *ackTs = nullptr;

  if (strncmp_P(line, PSTR("#OK,"), 4) == 0) {
    ackOk = true;
    ackTs = line + 4;
  } else if (strncmp_P(line, PSTR("#FAIL,"), 6) == 0) {
    ackOk = false;
    ackTs = line + 6;
  } else {
    return;
  }

  if (espLink.syncState == SYNC_IDLE || strcmp(ackTs, espLink.pendingTs) != 0) {
    return;
  }

  resolveSyncAttempt(ackOk, millis());
}

void pollEspSerial() {
  while (Serial.available()) {
    const char ch = static_cast<char>(Serial.read());
    if (ch == '\n') {
      espLink.rxBuf[espLink.rxLen] = '\0';
      espLink.rxLen = 0;
      processSerialLine(espLink.rxBuf);
    } else if (ch != '\r') {
      if (espLink.rxLen < sizeof(espLink.rxBuf) - 1) {
        espLink.rxBuf[espLink.rxLen++] = ch;
      } else {
        espLink.rxLen = 0;
      }
    }
  }
}

// ============================================================================
// Sleep & Wake Handling
// ============================================================================

void onWakeInterrupt() {
  detachInterrupt(digitalPinToInterrupt(Pins::WAKE));
  wakeFired = true;
}

void runSleepSequence(bool isNap) {
  const unsigned long now = millis();

  // Abort sleep if ESP-01S is currently holding the wake line LOW
  if (digitalRead(Pins::WAKE) == LOW) {
    currentMode = AUTO;
    if (isNap) {
      autoCycle.napRetryWaiting = true;
      autoCycle.napRetryStart   = now;
    } else {
      announceCurrentMode();
    }
    return;
  }

  serviceOutputs(now);

  if (isNap) {
    const unsigned long awakeMs = now - autoCycle.startMs;
    unsigned long napSecs = (awakeMs < Timing::SAMPLE_INTERVAL_MS)
                              ? (Timing::SAMPLE_INTERVAL_MS - awakeMs) / 1000UL
                              : 0UL;
    if (napSecs < Timing::MIN_NAP_SECS) {
      napSecs = Timing::MIN_NAP_SECS;
    }
    Serial.print(F("!N,"));
    Serial.println(napSecs);
  } else {
    Serial.println(F("!S"));
  }
  Serial.flush();

  cancelBuzzerPulse();
  sensors.powerOffAll();
  SPI.end();
  Wire.end();

  digitalWrite(Pins::SD_PWR, HIGH);
  pinMode(Pins::SD_CS, OUTPUT);    digitalWrite(Pins::SD_CS, LOW);
  pinMode(Pins::SPI_MOSI, OUTPUT); digitalWrite(Pins::SPI_MOSI, LOW);
  pinMode(Pins::SPI_SCK, OUTPUT);  digitalWrite(Pins::SPI_SCK, LOW);
  pinMode(Pins::SPI_MISO, INPUT);

  const uint8_t savedAdcsra = ADCSRA;
  ADCSRA    = 0;
  wakeFired = false;

  if (isNap) {
    // Keep Timer 2 active for fan PWM during nap; pause Timer 0 so millis() does not wake CPU
    set_sleep_mode(SLEEP_MODE_IDLE);
    const uint8_t savedTimsk0 = TIMSK0;
    TIMSK0 = 0;
    attachInterrupt(digitalPinToInterrupt(Pins::WAKE), onWakeInterrupt, LOW);

    while (!wakeFired) {
      noInterrupts();
      if (!wakeFired) {
        sleep_enable();
        interrupts();
        sleep_cpu();
        sleep_disable();
      }
      interrupts();
    }
    TIMSK0 = savedTimsk0;
  } else {
    set_sleep_mode(SLEEP_MODE_PWR_DOWN);
    noInterrupts();
    sleep_enable();
    attachInterrupt(digitalPinToInterrupt(Pins::WAKE), onWakeInterrupt, LOW);
    sleep_bod_disable();
    interrupts();
    sleep_cpu();
    sleep_disable();
  }

  // ---- Wake recovery ----
  ADCSRA = savedAdcsra;

  const unsigned long wakeStartMs = millis();
  while (digitalRead(Pins::WAKE) == LOW && (millis() - wakeStartMs < Timing::WAKE_RELEASE_MS)) {
    // Wait for ESP wake pulse to release
  }

  Wire.begin();
  Wire.setWireTimeout(25000, true);
  sensors.powerOnAll();
  sensors.clearReadings();

  const unsigned long resumeMs = millis();
  beginSdPowerUp(resumeMs);

  if (!isNap) {
    autoCycle.fan = FAN_MEDIUM;
    autoCycle.led = LED_OFF;
  }

  currentMode               = AUTO;
  sleepIsNap                = false;
  maintCtrl.buzzerOn        = false;
  maintCtrl.fan             = FAN_OFF;
  maintCtrl.led             = LED_OFF;
  maintCtrl.lastReportMs    = 0;
  alarmCtrl.mask            = 0;
  alarmCtrl.lastCheckMs     = 0;
  autoCycle.napRetryWaiting = false;
  cancelBuzzerPulse();

  beginAutoCycle(resumeMs);
  announceCurrentMode();
}

// ============================================================================
// Mode Loop Handlers
// ============================================================================

void runAutoMode(unsigned long now) {
  if (autoCycle.napRetryWaiting && (now - autoCycle.napRetryStart >= Timing::NAP_RETRY_MS)) {
    autoCycle.napRetryWaiting = false;
  }

  if (advanceAutoCycle(now) && !autoCycle.napRetryWaiting) {
    sleepIsNap  = true;
    currentMode = SLEEP;
    return;
  }

  if (autoCycle.sampled && storage.hasBacklog && espLink.syncState == SYNC_IDLE) {
    const unsigned long retryWait = espLink.isOnline ? Timing::RETRY_ONLINE_MS : Timing::RETRY_OFFLINE_MS;
    if (espLink.immediateBacklogTry || (now - espLink.lastBacklogMs >= retryWait)) {
      espLink.immediateBacklogTry = false;
      espLink.lastBacklogMs       = now;
      autoCycle.flushAttempted    = true;
      dispatchNextBacklogRecord(now);
    }
  }
}

void runMaintenanceMode(unsigned long now) {
  if (now - maintCtrl.lastReportMs >= Timing::LIVE_STATUS_MS) {
    maintCtrl.lastReportMs = now;
    transmitMaintTelemetry();
    transmitOutputsStatus();
  }

  if (sensors.isCheckDone(now)) {
    sensors.printCheckResult(Serial);
    transmitMaintTelemetry();
  }
}

void runSleepMode() {
  if (espLink.syncState == SYNC_IDLE) {
    runSleepSequence(sleepIsNap);
  }
}

// ============================================================================
// Arduino Entry Points
// ============================================================================

void setup() {
  Serial.begin(9600);

  pinMode(Pins::WAKE, INPUT);
  pinMode(Pins::BUZZER, OUTPUT);
  digitalWrite(Pins::BUZZER, LOW);
  pinMode(Pins::SD_PWR, OUTPUT);
  digitalWrite(Pins::SD_PWR, HIGH);

  outputs.begin();

  Wire.begin();
  Wire.setWireTimeout(25000, true);

  rtcReady = rtc.begin();
  if (rtcReady) {
#ifdef SET_RTC_NOW
    rtc.adjust(DateTime(F(__DATE__), F(__TIME__)));
#endif
  }

  sensors.begin();

  const unsigned long now = millis();
  beginSdPowerUp(now);
  beginAutoCycle(now);
  announceCurrentMode();

  // Non-blocking startup beep (replaces blocking delay(150))
  triggerBuzzerPulse(now, Timing::BOOT_BEEP_MS);
}

void loop() {
  unsigned long now = millis();

  serviceSdBoot(now);
  sensors.update(now);
  pollEspSerial();

  now = millis();
  if (espLink.syncState != SYNC_IDLE && (now - espLink.ackStartMs >= Timing::ACK_TIMEOUT_MS)) {
    resolveSyncAttempt(false, now);
  }

  switch (currentMode) {
    case AUTO:
      runAutoMode(now);
      break;

    case MAINTENANCE:
      runMaintenanceMode(now);
      break;

    case SLEEP:
      runSleepMode();
      break;
  }

  evaluateAlarms(now, false);
  serviceBuzzer(now);
  serviceOutputs(now);
}