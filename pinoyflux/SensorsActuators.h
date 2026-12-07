#ifndef SENSORS_ACTUATORS_H
#define SENSORS_ACTUATORS_H

#include <Arduino.h>
#include <SoftwareSerial.h>
#include <Adafruit_SGP30.h>
#include <DHT.h>
#include <PMS.h>

// =====================================================
// SENSORS (PMS7003, SGP30, DHT22)
// =====================================================

const uint16_t VAL_NA_U16 = 0xFFFF;
const int16_t  VAL_NA_I16 = -32768;

struct Reading {
  uint16_t pm1, pm25, pm10, eco2, tvoc;
  int16_t  temp10, hum10;
};

class SensorHub {
public:
  SensorHub(uint8_t pmsRx, uint8_t pmsTx, uint8_t pmsSw,
            uint8_t sgpSw, uint8_t dhtVcc, uint8_t dhtPin);

  void begin();
  void update(unsigned long now);

  // Power control: bit0 = PMS7003, bit1 = SGP30, bit2 = DHT22
  void setPower(uint8_t bit, bool on);
  void applyPower(uint8_t mask);
  void powerOffAll();
  void powerOnAll();

  void readDht();
  void clearReadings();

  // Non-blocking sensor check (for MAINTENANCE mode)
  void startCheck(char which);
  bool isCheckDone(unsigned long now);
  void printCheckResult(Print &out);

  // Getters
  const Reading& getReading() const { return _cur; }
  uint8_t getPowerMask() const { return _pwrMask; }
  bool isSgpOk() const { return _sgpOk; }

  // Formatting helpers
  static void printU16Val(Print &out, uint16_t v, bool comma);
  static void printFixed1(Print &out, int16_t v, bool comma);
  static void printReading(Print &out, const Reading &r);

private:
  uint8_t _pmsRx, _pmsSw, _sgpSw, _dhtVcc, _dhtPin;

  SoftwareSerial _pmsSerial;
  PMS _pms;
  Adafruit_SGP30 _sgp;
  DHT _dht;

  Reading _cur;
  uint8_t _pwrMask;
  bool _sgpOk;

  // Non-blocking init timers
  bool _sgpInitPending, _dhtInitPending;
  unsigned long _sgpReadyAt, _dhtReadyAt, _pmsOnAt, _lastSgp;

  // Non-blocking maintenance check state
  bool _checkActive;
  char _checkTarget;
  unsigned long _checkUntil;

  static int16_t floatToTenths(float f);
  void pollPms();
};

// =====================================================
// ACTUATORS (12 V fan, status LED)
// =====================================================

// 12 V fan on a PWM pin (IRLZ44N low-side switch) and a red / green status LED.
// Yellow = red and green on together.

// Fan speeds as PWM duty (0-255). Many 12 V fans stall below about 30 %, so SLOW is not lower.
// Change these three numbers to tune the speeds.
const uint8_t FAN_DUTY_SLOW   = 90;    // about 35 %
const uint8_t FAN_DUTY_MEDIUM = 165;   // about 65 %
const uint8_t FAN_DUTY_FAST   = 255;   // 100 %

enum FanLevel : uint8_t { FAN_OFF = 0, FAN_SLOW = 1, FAN_MEDIUM = 2, FAN_FAST = 3 };
enum LedColor : uint8_t { LED_OFF, LED_GREEN, LED_YELLOW, LED_RED, LED_MAINT };   // LED_MAINT = blinks green, yellow, red

class Outputs {
public:
  Outputs(uint8_t fanPin, uint8_t ledRedPin, uint8_t ledGreenPin, bool ledCommonAnode);

  void begin();
  void setFan(FanLevel level);
  void setLed(LedColor color);

  // Call often. It writes the fan PWM every time because tone() on the buzzer takes over
  // timer 2 and disconnects the PWM output of pin 3; writing again reconnects it.
  void update(unsigned long now);

  bool takeChanged();                       // true once after the fan level or LED colour changed
  void printStatus(Print &out) const;       // "%<level>,<percent>,<led code>"

  FanLevel fanLevel() const { return _fan; }
  LedColor ledColor() const { return _led; }

private:
  uint8_t _fanPin, _red, _green;
  bool _anode;
  FanLevel _fan;
  LedColor _led;
  bool _changed;

  uint8_t duty() const;
  uint8_t percent() const;
  char ledCode() const;
  void writeLed(bool red, bool green);
};

#endif
