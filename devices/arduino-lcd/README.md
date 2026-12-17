# NeoShield wall display (ESP32 + 16x2 LCD)

A small display for the ward that shows two numbers:

- **P1 ALERTS** – high-priority alerts that still await review.
- **OVERDUE ACT** – corrective actions whose due date has passed.

Line 2 changes every 3 seconds between the overdue count and `CHECK IPC QUEUE`.

The display shows counts only. It shows no patient ID, no name and no alert text.

## Parts

| Part | Note |
| --- | --- |
| ESP32 development board | WiFi is built in |
| 16x2 LCD with I2C backpack | The backpack needs 4 wires only |
| 4 jumper wires | VCC, GND, SDA, SCL |
| USB power supply | 5 V, 1 A is enough |

## Wiring

| LCD pin | ESP32 pin |
| --- | --- |
| VCC | VIN (5 V) |
| GND | GND |
| SDA | GPIO 21 |
| SCL | GPIO 22 |

Most I2C backpacks use address `0x27`. If the screen stays blank, try `0x3F` in the sketch.

## Step 1 – Create the device key

The key is read-only and it can be revoked. It gives access to counts only.

```
php database/migrate.php
php database/device_token.php create "Ward LCD" 1
```

The command prints the key one time. Copy it into the sketch. Do not commit it.

To see the devices:

```
php database/device_token.php list
```

To block one device:

```
php database/device_token.php revoke 1
```

## Step 2 – Set the sketch

Open `neoshield_lcd.ino` in the Arduino IDE. Change four values:

```cpp
const char *WIFI_SSID = "...";
const char *WIFI_PASS = "...";
const char *API_BASE  = "http://192.168.1.10:8080";  // the computer that runs the API
const char *DEVICE_KEY = "...";                       // from step 1
```

Install the library **LiquidCrystal I2C** (by Frank de Brabander) from the Library Manager. Select the board **ESP32 Dev Module** and upload.

## Step 3 – Check the data

The API must be reachable from the same network:

```
php -S 0.0.0.0:8080 -t backend/public backend/public/index.php
curl -H "X-Device-Key: YOUR_KEY" http://192.168.1.10:8080/api/device/summary
```

The reply looks like this:

```json
{
  "p1_alerts": 14,
  "alerts_awaiting": 62,
  "overdue_actions": 1,
  "as_of": "2026-12-11T12:40:00+00:00",
  "scope": "facility_1"
}
```

`P1` means priority 1. An alert is "awaiting review" while its status is `new`, `assigned` or `under_review`.

## What the screen shows

| Line 1 | Line 2 (changes every 3 s) |
| --- | --- |
| `P1 ALERTS: 14` | `OVERDUE ACT: 1` / `CHECK IPC QUEUE` |
| `P1 ALERTS: 0` | `OVERDUE ACT: 0` / `CHECK IPC QUEUE` |
| `P1 ALERTS: --` | `NO CONNECTION` |

The display reads the API once a minute. The numbers update within one minute after a review.

## Privacy and safety

- The device key is a secret. Keep it out of git and out of screenshots.
- The response has counts only. It cannot be used to read a patient record.
- One key belongs to one facility. The counts stay inside that facility.
- Revoke the key when the device is removed or lost.
- The display supports human review. It does not diagnose infection.

## Files

| File | Purpose |
| --- | --- |
| `neoshield_lcd.ino` | ESP32 sketch |
| `../../backend/src/Controllers/DeviceController.php` | API endpoint |
| `../../database/device_token.php` | Key management |
| `../../database/migrations/003_device_tokens.sql` | Table for the keys |
