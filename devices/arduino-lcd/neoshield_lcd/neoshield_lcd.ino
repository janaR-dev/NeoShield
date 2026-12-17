/*
 * NeoShield wall display
 * ESP32 + 16x2 I2C LCD
 *
 * Line 1: P1 ALERTS: 14        (high-priority alerts that await review)
 * Line 2: OVERDUE ACT: 1       (cycles every 3 s with CHECK IPC QUEUE)
 *
 * The display reads aggregate counts only. It shows no patient id, no name,
 * no alert text. The device key is read-only and can be revoked at any time.
 *
 * Libraries (Arduino IDE > Library Manager):
 *   - LiquidCrystal I2C (by Frank de Brabander)
 *   - WiFi and HTTPClient are part of the ESP32 board package.
 *
 * Wiring (I2C backpack):
 *   LCD VCC -> ESP32 VIN (5 V from USB)   (3V3 also works on most modules)
 *   LCD GND -> ESP32 GND
 *   LCD SDA -> ESP32 GPIO 21
 *   LCD SCL -> ESP32 GPIO 22
 */

#include <WiFi.h>
#include <HTTPClient.h>
#include <Wire.h>
#include <LiquidCrystal_I2C.h>

// ---------------------------------------------------------------- settings
const char *WIFI_SSID = "Ramadan";
const char *WIFI_PASS = "12332112mM";

// Base URL of the NeoShield API. Use the computer that runs the PHP server.
const char *API_BASE = "http://192.168.1.10:8080";

// Read-only device key from: php database/device_token.php create "Ward LCD" 1
const char *DEVICE_KEY = "88be9f0ddd3c8d65c21736564537efb589cc2cb4e75e4d28";

const unsigned long POLL_MS = 60000UL;   // read the API once a minute
const unsigned long ROTATE_MS = 3000UL;  // change line 2 every 3 s
const unsigned long WIFI_RETRY_MS = 10000UL;

// I2C address: 0x27 is common, some modules use 0x3F.
LiquidCrystal_I2C lcd(0x27, 16, 2);

// ---------------------------------------------------------------- state
int p1Alerts = 0;
int overdueActions = 0;
bool haveData = false;
bool showQueueHint = false;
unsigned long lastPoll = 0;
unsigned long lastRotate = 0;
unsigned long lastWifiTry = 0;

// ---------------------------------------------------------------- display
void printLine(uint8_t row, const String &text) {
  String line = text;
  while (line.length() < 16) {
    line += ' ';
  }
  lcd.setCursor(0, row);
  lcd.print(line.substring(0, 16));
}

void render() {
  if (!haveData) {
    printLine(0, "P1 ALERTS: --");
    printLine(1, "NO CONNECTION");
    return;
  }
  printLine(0, String("P1 ALERTS: ") + p1Alerts);
  if (showQueueHint) {
    printLine(1, "CHECK IPC QUEUE");
  } else {
    printLine(1, String("OVERDUE ACT: ") + overdueActions);
  }
}

// ---------------------------------------------------------------- network
bool connectWifi() {
  if (WiFi.status() == WL_CONNECTED) {
    return true;
  }
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASS);
  printLine(1, "WiFi connecting");
  unsigned long start = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - start < 20000UL) {
    delay(500);
    Serial.print('.');
  }
  Serial.println();
  return WiFi.status() == WL_CONNECTED;
}

int readInt(const String &body, const char *key) {
  int at = body.indexOf(key);
  if (at < 0) {
    return 0;
  }
  at += strlen(key);
  while (at < (int)body.length() && body[at] == ' ') {
    at++;
  }
  int value = 0;
  bool any = false;
  while (at < (int)body.length() && isDigit(body[at])) {
    value = value * 10 + (body[at] - '0');
    at++;
    any = true;
  }
  return any ? value : 0;
}

void fetchSummary() {
  if (!connectWifi()) {
    haveData = false;
    return;
  }
  HTTPClient http;
  http.setTimeout(8000);
  String url = String(API_BASE) + "/api/device/summary";
  if (!http.begin(url)) {
    haveData = false;
    return;
  }
  http.addHeader("X-Device-Key", DEVICE_KEY);
  http.addHeader("Accept", "application/json");
  int code = http.GET();
  if (code == 200) {
    String body = http.getString();
    p1Alerts = readInt(body, "\"p1_alerts\":");
    overdueActions = readInt(body, "\"overdue_actions\":");
    haveData = true;
    Serial.println(body);
  } else {
    Serial.print("HTTP ");
    Serial.println(code);
    haveData = false;
  }
  http.end();
}

// ---------------------------------------------------------------- setup/loop
void setup() {
  Serial.begin(115200);
  Wire.begin(21, 22);
  lcd.init();
  lcd.backlight();
  printLine(0, "NeoShield");
  printLine(1, "Starting...");
  connectWifi();
  fetchSummary();
  lastPoll = millis();
  lastRotate = millis();
}

void loop() {
  unsigned long now = millis();

  if (now - lastPoll >= POLL_MS) {
    lastPoll = now;
    fetchSummary();
  }

  if (now - lastRotate >= ROTATE_MS) {
    lastRotate = now;
    showQueueHint = !showQueueHint;
    render();
  }

  if (!haveData && WiFi.status() != WL_CONNECTED && now - lastWifiTry >= WIFI_RETRY_MS) {
    lastWifiTry = now;
    fetchSummary();
  }
}
