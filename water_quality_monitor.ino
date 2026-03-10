/**
 * water_quality_monitor.ino
 * ESP32 Water Quality Monitoring System
 * Reads Temperature (DS18B20), pH, and Turbidity sensors
 * Transmits data via Serial and Wi-Fi (HTTP POST to local server)
 *
 * Wiring:
 *   DS18B20  → GPIO 4  (with 4.7kΩ pull-up to 3.3V)
 *   pH Sensor Analog Out → GPIO 34
 *   Turbidity Sensor Analog Out → GPIO 35
 */

#include <OneWire.h>
#include <DallasTemperature.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <ArduinoJson.h>

// ─── Wi-Fi Credentials ────────────────────────────────────────────────────────
const char* WIFI_SSID     = "YOUR_WIFI_SSID";
const char* WIFI_PASSWORD = "YOUR_WIFI_PASSWORD";

// ─── Local Server Endpoint (Python HTTP listener) ─────────────────────────────
const char* SERVER_URL = "http://192.168.1.100:5000/data";  // Update IP as needed

// ─── Pin Definitions ──────────────────────────────────────────────────────────
#define ONE_WIRE_BUS   4    // DS18B20 data pin
#define PH_SENSOR_PIN  34   // pH analog input (ADC1)
#define TURB_SENSOR_PIN 35  // Turbidity analog input (ADC1)

// ─── Sampling Interval ────────────────────────────────────────────────────────
#define SAMPLE_INTERVAL_MS 5000   // 5 seconds between readings

// ─── Calibration Constants ────────────────────────────────────────────────────
// pH: Map raw ADC (0–4095) to pH 0–14
// Adjust OFFSET and SLOPE after calibrating with pH 4 & pH 7 buffer solutions
#define PH_OFFSET   0.00f
#define PH_SLOPE    3.41f   // (14.0 / 4095) * (3300 / 1000) approx factor

// Turbidity: Voltage-to-NTU curve (typical SEN0189 module)
// NTU = -1120.4 * V^2 + 5742.3 * V - 4352.9  (for 2.5V–4.2V range)
// Values outside calibrated range are clamped to 0–3000 NTU

// ─── OneWire / DallasTemperature Setup ───────────────────────────────────────
OneWire           oneWire(ONE_WIRE_BUS);
DallasTemperature tempSensor(&oneWire);

// ─── Function Prototypes ──────────────────────────────────────────────────────
float readTemperature();
float readPH();
float readTurbidity();
void  sendDataWiFi(float temp, float ph, float turbidity);
void  sendDataSerial(float temp, float ph, float turbidity);
void  connectWiFi();

// ─────────────────────────────────────────────────────────────────────────────
void setup() {
  Serial.begin(115200);
  Serial.println("\n[BOOT] Water Quality Monitor starting...");

  // Start temperature sensor library
  tempSensor.begin();
  Serial.println("[INIT] DS18B20 initialized.");

  // Configure ADC resolution (12-bit = 0–4095)
  analogReadResolution(12);
  analogSetAttenuation(ADC_11db);  // Full 0–3.3 V range
  Serial.println("[INIT] ADC configured (12-bit, 11dB attenuation).");

  // Connect to Wi-Fi
  connectWiFi();
}

// ─────────────────────────────────────────────────────────────────────────────
void loop() {
  float temperature = readTemperature();
  float ph          = readPH();
  float turbidity   = readTurbidity();

  // Always output to Serial (useful for debugging / Python serial logger)
  sendDataSerial(temperature, ph, turbidity);

  // Send via Wi-Fi if connected
  if (WiFi.status() == WL_CONNECTED) {
    sendDataWiFi(temperature, ph, turbidity);
  } else {
    Serial.println("[WARN] Wi-Fi disconnected. Attempting reconnect...");
    connectWiFi();
  }

  delay(SAMPLE_INTERVAL_MS);
}

// ─── Read Temperature (°C) ───────────────────────────────────────────────────
float readTemperature() {
  tempSensor.requestTemperatures();
  float tempC = tempSensor.getTempCByIndex(0);

  if (tempC == DEVICE_DISCONNECTED_C) {
    Serial.println("[ERROR] DS18B20 disconnected or not found!");
    return -999.0f;
  }
  return tempC;
}

// ─── Read pH (0–14) ──────────────────────────────────────────────────────────
float readPH() {
  // Average multiple samples to reduce ADC noise
  const int SAMPLES = 10;
  long sum = 0;
  for (int i = 0; i < SAMPLES; i++) {
    sum += analogRead(PH_SENSOR_PIN);
    delay(10);
  }
  float adcAvg = (float)sum / SAMPLES;

  // Convert ADC value to voltage (3.3V reference, 12-bit)
  float voltage = adcAvg * (3.3f / 4095.0f);

  // Convert voltage to pH using linear calibration
  // Typical: pH = 7 + ((2.5 - voltage) / PH_SLOPE)
  float ph = 7.0f + ((2.5f - voltage) / PH_SLOPE) + PH_OFFSET;
  ph = constrain(ph, 0.0f, 14.0f);
  return ph;
}

// ─── Read Turbidity (NTU) ────────────────────────────────────────────────────
float readTurbidity() {
  const int SAMPLES = 10;
  long sum = 0;
  for (int i = 0; i < SAMPLES; i++) {
    sum += analogRead(TURB_SENSOR_PIN);
    delay(10);
  }
  float adcAvg = (float)sum / SAMPLES;

  // Convert ADC to voltage
  float voltage = adcAvg * (3.3f / 4095.0f);

  // Polynomial approximation (SEN0189 characteristic curve)
  float ntu = -1120.4f * voltage * voltage + 5742.3f * voltage - 4352.9f;
  ntu = constrain(ntu, 0.0f, 3000.0f);
  return ntu;
}

// ─── Send Data via Serial (CSV format) ──────────────────────────────────────
void sendDataSerial(float temp, float ph, float turbidity) {
  // Format: TEMP:<val>,PH:<val>,TURB:<val>
  Serial.print("TEMP:");   Serial.print(temp, 2);
  Serial.print(",PH:");    Serial.print(ph, 2);
  Serial.print(",TURB:");  Serial.println(turbidity, 2);
}

// ─── Send Data via Wi-Fi (HTTP POST JSON) ────────────────────────────────────
void sendDataWiFi(float temp, float ph, float turbidity) {
  HTTPClient http;
  http.begin(SERVER_URL);
  http.addHeader("Content-Type", "application/json");

  // Build JSON payload using ArduinoJson
  StaticJsonDocument<128> doc;
  doc["temperature"] = round(temp * 100.0f) / 100.0f;
  doc["ph"]          = round(ph  * 100.0f) / 100.0f;
  doc["turbidity"]   = round(turbidity * 100.0f) / 100.0f;

  String payload;
  serializeJson(doc, payload);

  int httpCode = http.POST(payload);

  if (httpCode == HTTP_CODE_OK) {
    Serial.println("[HTTP] Data sent successfully.");
  } else {
    Serial.printf("[HTTP] POST failed, error: %s\n", http.errorToString(httpCode).c_str());
  }
  http.end();
}

// ─── Connect to Wi-Fi ────────────────────────────────────────────────────────
void connectWiFi() {
  Serial.printf("[WIFI] Connecting to %s", WIFI_SSID);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);

  int attempts = 0;
  while (WiFi.status() != WL_CONNECTED && attempts < 20) {
    delay(500);
    Serial.print(".");
    attempts++;
  }

  if (WiFi.status() == WL_CONNECTED) {
    Serial.printf("\n[WIFI] Connected! IP: %s\n", WiFi.localIP().toString().c_str());
  } else {
    Serial.println("\n[WIFI] Failed to connect. Will retry next cycle.");
  }
}
