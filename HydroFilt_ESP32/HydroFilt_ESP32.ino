/*
 * =============================================================================
 * HydroFilt – ESP32 Firmware
 *
 * Features:
 *   - pH, turbidity, temperature, and TDS monitoring
 *   - Wi-Fi communication with HydroFilt website/API
 *   - MicroSD offline logging and catch-up synchronization
 *   - SIM900A SMS alerts when internet/API is unavailable
 *   - Manual filtration pump control
 *   - Website-configured monitoring thresholds
 *
 * =============================================================================
 */

#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <ArduinoJson.h>
#include <OneWire.h>
#include <DallasTemperature.h>
#include <SPI.h>
#include <SD.h>
#include <time.h>
#include <HardwareSerial.h>
#include <Preferences.h>

// MicroSD offline logging. Set to true only if a working SD card module is
// connected again (pins below). When false the SD code is skipped entirely,
// GPIO 5/18/19/32 stay free, and GSM SMS alerts still work while offline.
#define SD_CARD_ENABLED false

#define SD_CS   5
#define SD_SCK  18
#define SD_MOSI 32
#define SD_MISO 19

SPIClass sdSPI(VSPI);

// ── SIM900A GSM ───────────────────────────────────────────────────────────
#define SIM900_RX_PIN 22
#define SIM900_TX_PIN 21
#define SIM900_BAUD   9600

HardwareSerial SIM900(2);
Preferences preferences;

// Recipient cellphone number for SMS alerts
// Example: 0917XXXXXXX -> +63917XXXXXXX
const char* ALERT_PHONE_NUMBER = "+639936208330";

// =============================================================================
// ── CONFIGURATION — edit these before flashing ───────────────────────────────
// =============================================================================

// ── Wi-Fi ─────────────────────────────────────────────────────────────────
const char* WIFI_SSID     = "bwahahaha";       // ← Change this
const char* WIFI_PASSWORD = "zxcvbnm.";   // ← Change this

// ── Server address ────────────────────────────────────────────────────────
// Change ONLY this line when moving servers. Keep the trailing slash.
//   Local XAMPP : "http://<your-PC-LAN-IP>/capstonewebsite/"   ('localhost' does NOT work from ESP32)
//   Live server : "https://yourdomain.com/"   (or "https://yourdomain.com/capstonewebsite/" if in a subfolder)
// Both http:// and https:// are supported.
#define SERVER_BASE "http://10.21.53.164/capstonewebsite/"

const char* SERVER_URL         = SERVER_BASE "api/sensor_data.php";
const char* API_URL_CMD_POLL   = SERVER_BASE "pending_command.php";
const char* API_URL_CMD_RESULT = SERVER_BASE "command_result.php";

const char* API_URL_THRESHOLDS = SERVER_BASE "latest_reading.php";

// ── Device token ─────────────────────────────────────────────────────────
// The SHA-256 of this value must be stored in devices.token_hash in the DB.
// KEEP THIS PRIVATE. Do not commit this file to a public repository.
const char* DEVICE_TOKEN  = "kzITi49G1dvaHq3DBLPf0V72W8MElm6huNCYO5ceSwAFZjrp";  // ← Change this
const char* DEVICE_LABEL  = "ESP32-Unit-1";

// ── HTTP / HTTPS transport ───────────────────────────────────────────────
// Picks a plain or TLS client based on the URL scheme so the same firmware
// works with local XAMPP (http) and a live host with SSL (https).
// setInsecure() encrypts traffic but skips certificate verification, which
// avoids having to embed and renew the host's root certificate.
// (beginRequest() itself is defined after filtStateToApi() below — the Arduino
//  IDE inserts auto-prototypes before the FIRST function in the file, so no
//  function may appear above the FiltrationState enum.)
WiFiClient       gHttpClient;
WiFiClientSecure gHttpsClient;

// Philippine Time / NTP
const char* NTP_SERVER = "pool.ntp.org";
const long GMT_OFFSET_SEC = 8 * 60 * 60;  // UTC+8 Philippines
const int DAYLIGHT_OFFSET_SEC = 0;        // No daylight saving time
// =============================================================================
// ── PUMP CONFIGURATION ────────────────────────────────────────────────────────
// =============================================================================

// GPIO pin connected to the pump relay input.
#define FILTRATION_PUMP_PIN 26
#define NORMAL_PUMP_PIN     25

// Set PUMP_ACTIVE_LOW to true if using an active-LOW relay module
// (most Chinese relay boards are active-LOW: LOW = relay ON, HIGH = relay OFF).
// Set to false for active-HIGH relay or MOSFET gate (HIGH = pump ON).
#define PUMP_ACTIVE_LOW  false

// TEST MODE: when true, pump GPIO is NOT driven — only state/logs are updated.
// IMPORTANT: Keep TEST MODE true until you have verified the wiring is correct.
// Only set to false after checking:
//   1. MOSFET/relay wiring is correct per the wiring diagram.
//   2. Pump power supply voltage/current matches the pump specifications.
//   3. Flyback diode is installed if using a DC motor pump.
//   4. Common ground between ESP32 and pump PSU is confirmed.
#define PUMP_TEST_MODE  false  // false = relay pins are really driven (set true to dry-run without the relay)

// Maximum seconds the pump is allowed to run before the ESP32 forces it OFF.
// This is a LOCAL firmware safety limit independent of the server setting.
// The server sends its own max_runtime_secs value which overrides this default.
#define MAX_PUMP_RUNTIME_SECONDS  1800   // 30 minutes default

// Warn threshold: generate a serial warning N seconds before hard cutoff.
#define WARN_PUMP_RUNTIME_SECONDS 1500   // 25 minutes default

// =============================================================================
// ── PIN ASSIGNMENTS ────────────────────────────────────────────────────────
// =============================================================================
#define TURBIDITY_PIN  34
#define PH_PIN         35
#define TDS_PIN        33
#define ONE_WIRE_PIN    4
// Spare pins jumpered to the DS18B20 DATA line to strengthen the pull-up when
// no 4.7k resistor is available (see setup). Remove the jumpers once a real
// resistor is fitted; leaving these pins as pulled-up inputs is harmless.
const int TEMP_PULLUP_HELPER_PINS[] = {13, 14, 23};
#define MANUAL_SWITCH_PIN 27

// =============================================================================
// ── TIMING ────────────────────────────────────────────────────────────────────
// =============================================================================
#define READING_INTERVAL_MS       10000UL   // Sensor read + API send: retry every 10 s, even after server failure
#define COMMAND_POLL_INTERVAL_MS    250UL   // Prioritize manual commands
#define WIFI_CONNECT_TIMEOUT_MS   1000UL // Wi-Fi connect timeout per attempt
#define HTTP_TIMEOUT_MS            8000     // HTTP request timeout
#define THRESHOLD_REFRESH_INTERVAL_MS 60000UL   // Refresh Settings every 60 seconds

// =============================================================================
// ── pH CALIBRATION ────────────────────────────────────────────────────────────
// Replace after two-point calibration with pH 4.0 and pH 7.0 buffer solutions.
// =============================================================================
// Two-point calibration measured on THIS probe (2026-11-25), no buffer
// solutions available - approximate (about +/-0.5 pH):
//   white vinegar          ≈ pH 2.9 → ADC 2444
//   bottled "pH 9" water   ≈ pH 9.0 → ADC 2201
// Old untested defaults were 2800 @ pH 4.0 and 2048 @ pH 7.0.
// Replace with real buffer readings (e.g. 4.00 and 6.86) when available.
const int   PH_CAL_ADC_LOW  = 2444;   // ADC count at the acidic point
const int   PH_CAL_ADC_MID  = 2201;   // ADC count at the alkaline point
const float PH_CAL_VAL_LOW  = 2.9f;
const float PH_CAL_VAL_MID  = 9.0f;
#define PH_SAMPLE_COUNT  10

// =============================================================================
// ── TURBIDITY CALIBRATION ─────────────────────────────────────────────────────
// Replace after calibration with clear water (0 NTU) and a reference standard.
// =============================================================================
const int   TURB_CAL_ADC_CLEAR  = 3800;   // ADC in clear water ← calibrate
const int   TURB_CAL_ADC_50NTU  = 2500;   // ADC at reference   ← calibrate
const float TURB_CAL_NTU_REF    = 50.0f;  // NTU of the reference solution
#define TURB_SAMPLE_COUNT  10

// =============================================================================
// ── FILTRATION STATE MACHINE ──────────────────────────────────────────────────
// =============================================================================
enum FiltrationState {
    FILT_IDLE      = 0,
    FILT_RUNNING   = 1,
    FILT_STOPPING  = 2,
    FILT_COMPLETED = 3,
    FILT_ERROR     = 4
};

const char* filtStateNames[] = {
    "IDLE", "RUNNING", "STOPPING", "COMPLETED", "ERROR"
};

// Inline helper: state → filtration_status string for the PHP API
const char* filtStateToApi(FiltrationState s) {
    switch (s) {
        case FILT_RUNNING:   return "on";
        case FILT_STOPPING:  return "on";   // still physically running until confirmed off
        default:             return "off";
    }
}

// Open an HTTP or HTTPS request depending on the URL scheme (see gHttpsClient above)
bool beginRequest(HTTPClient& http, const char* url) {
    if (strncmp(url, "https://", 8) == 0) {
        gHttpsClient.setInsecure();
        return http.begin(gHttpsClient, url);
    }
    return http.begin(gHttpClient, url);
}

// =============================================================================
// ── GLOBAL STATE ──────────────────────────────────────────────────────────────
// =============================================================================
bool gSdReady = false;

OneWire           oneWire(ONE_WIRE_PIN);
DallasTemperature tempSensor(&oneWire);


// Sensor globals (updated every reading cycle)
float gPh          = NAN;
float gTurbidity   = NAN;
float gTemperature = NAN;
float gTds         = NAN;
String gReadingTimestamp;

// Connectivity
bool  gWifiConnected = false;
bool  gLastSendOk    = false;
int   gSendFailStreak = 0;            // consecutive failed sensor uploads
#define SMS_OFFLINE_MIN_FAILURES 3    // ~30 s of failures before an offline SMS

// GSM alert anti-spam
bool gOfflineAlertSent = false;
unsigned long gLastGsmAlertMs = 0;
bool gGsmReady = false;   // SIM900A answered, SIM ready, registered on network
#define GSM_STATUS_CHECK_INTERVAL_MS 300000UL  // re-check every 5 minutes
#define GSM_ALERT_COOLDOWN_MS 900000UL  // 15 minutes

// Filtration FSM
FiltrationState gFiltState        = FILT_IDLE;
bool gNormalPumpOn = false;
unsigned long   gPumpStartMs      = 0;       // millis() when pump last turned ON
int             gPendingCommandId = -1;      // command_id currently being processed
bool            gWarnSent         = false;   // prevents duplicate warn log per cycle
int             gRuntimeMaxSecs   = MAX_PUMP_RUNTIME_SECONDS;   // may be updated by server

// Timing
unsigned long lastReadingMs          = 0;
unsigned long lastCmdPollMs          = 0;
unsigned long lastThresholdRefreshMs = 0;
unsigned long lastWifiReconnectMs = 0;
#define WIFI_RECONNECT_INTERVAL_MS 10000UL

// =============================================================================
// ── PUMP CONTROL ──────────────────────────────────────────────────────────────
// =============================================================================

/**
 * Set the physical pump state.
 * Respects PUMP_ACTIVE_LOW polarity and PUMP_TEST_MODE.
 *
 * @param on   true = turn pump ON, false = turn pump OFF
 */
void setPump(bool on) {

    if (on) {
        setNormalPump(false);
    }

#if PUMP_TEST_MODE

    Serial.print("[PUMP TEST MODE] Pump would be: ");
    Serial.println(on ? "ON" : "OFF");

#else

    bool gpioLevel;

    if (PUMP_ACTIVE_LOW) {
        gpioLevel = !on;
    } else {
        gpioLevel = on;
    }

    digitalWrite(FILTRATION_PUMP_PIN, gpioLevel ? HIGH : LOW);

    Serial.print("[PUMP] GPIO ");
    Serial.print(FILTRATION_PUMP_PIN);
    Serial.print(" → ");
    Serial.println(gpioLevel ? "HIGH" : "LOW");

#endif

    Serial.print("[PUMP] State: ");
    Serial.println(on ? "ON" : "OFF");
}


// BAGONG FUNCTION PARA SA NORMAL PUMP
void setNormalPump(bool on) {

    if (on) {
        setPump(false);
    }

    bool gpioLevel;

    if (PUMP_ACTIVE_LOW) {
        gpioLevel = !on;
    } else {
        gpioLevel = on;
    }

    #if !PUMP_TEST_MODE
    digitalWrite(NORMAL_PUMP_PIN, gpioLevel ? HIGH : LOW);
#else
    Serial.println("[NORMAL PUMP TEST MODE] GPIO output disabled.");
#endif

    gNormalPumpOn = on;

    Serial.print("[NORMAL PUMP] State: ");
    Serial.println(on ? "ON" : "OFF");
}

void emergencyPumpOff(const char* reason) {
    setPump(false);
    setNormalPump(false);

    Serial.print("[SAFETY] Both pumps OFF: ");
    Serial.println(reason);
}

// =============================================================================
// ── FILTRATION FSM TRANSITIONS ────────────────────────────────────────────────
// =============================================================================

/**
 * Transition FSM to RUNNING: turn pump ON, record start time.
 */
void filtrationStart(int commandId) {
    Serial.println("[FSM] Transition: IDLE → RUNNING");
    gPendingCommandId = commandId;
    gPumpStartMs      = millis();
    gWarnSent         = false;
    setPump(true);
    gFiltState = FILT_RUNNING;
}

/**
 * Transition FSM to STOPPING: begin graceful shutdown.
 */
void filtrationStop(int commandId) {
    Serial.println("[FSM] Transition: RUNNING → STOPPING");
    gPendingCommandId = commandId;
    setPump(false);
    gFiltState = FILT_STOPPING;
}

/**
 * Confirm STOPPING → COMPLETED after pump_off command executed.
 */
void filtrationComplete() {
    Serial.println("[FSM] Transition: STOPPING → COMPLETED");
    gFiltState = FILT_COMPLETED;
}

/**
 * Transition to ERROR state (safety timeout or hardware fault).
 * Always ensures pump is physically OFF before setting error state.
 */
void filtrationError(const char* reason) {
    emergencyPumpOff(reason);
    Serial.print("[FSM] Transition: ERROR — ");
    Serial.println(reason);
    gFiltState = FILT_ERROR;
}

// =============================================================================
// ── SENSOR READING FUNCTIONS ──────────────────────────────────────────────────
// =============================================================================

int readADCAverage(int pin, int samples) {
    long sum = 0;
    for (int i = 0; i < samples; i++) {
        sum += analogRead(pin);
        delay(5);
    }
    return (int)(sum / samples);
}

float adcToPh(int adcValue) {
    if (adcValue < 50 || adcValue > 4000) return NAN;
    float slope = (PH_CAL_VAL_MID - PH_CAL_VAL_LOW)
                / (float)(PH_CAL_ADC_MID - PH_CAL_ADC_LOW);
    float ph = PH_CAL_VAL_LOW + slope * (adcValue - PH_CAL_ADC_LOW);
    if (ph < 0.0f || ph > 14.0f) return NAN;
    return ph;
}

float adcToNtu(int adcValue) {
    if (adcValue < 50) return NAN;
    float slope = TURB_CAL_NTU_REF
                / (float)(TURB_CAL_ADC_CLEAR - TURB_CAL_ADC_50NTU);
    float ntu = slope * (TURB_CAL_ADC_CLEAR - adcValue);
    if (ntu < 0.0f)     ntu = 0.0f;
    if (ntu > 10000.0f) return NAN;
    return ntu;
}

float readPh() {
    int raw = readADCAverage(PH_PIN, PH_SAMPLE_COUNT);
    Serial.print("[pH] ADC: "); Serial.println(raw);
    return adcToPh(raw);
}

float readTurbidity(int pin) {
    if (pin < 0) return NAN;
    int raw = readADCAverage(pin, TURB_SAMPLE_COUNT);
    Serial.print("[Turb pin "); Serial.print(pin);
    Serial.print("] ADC: "); Serial.println(raw);
    return adcToNtu(raw);
}

// DS18B20 read with retries and bus re-scan.
// Special values the sensor reports when something is wrong:
//   -127 °C → no response on the data wire (loose wire / missing 4.7k pull-up)
//     85 °C → power-on-reset value (sensor lost power mid-read: VCC/GND contact)
#define TEMP_READ_ATTEMPTS 3

float readTemperature() {
    for (int attempt = 1; attempt <= TEMP_READ_ATTEMPTS; attempt++) {
        if (tempSensor.getDeviceCount() == 0) {
            tempSensor.begin();   // re-detect a sensor that dropped off the bus
        }

        tempSensor.requestTemperatures();
        float t = tempSensor.getTempCByIndex(0);

        bool noResponse   = (t == DEVICE_DISCONNECTED_C);
        bool powerOnReset = (t == 85.0f);
        bool outOfRange   = (t < -55.0f || t > 125.0f);

        if (!noResponse && !powerOnReset && !outOfRange) {
            if (attempt > 1) {
                Serial.printf("[Temp] OK on attempt %d/%d\n", attempt, TEMP_READ_ATTEMPTS);
            }
            return t;
        }

        if (noResponse) {
            Serial.printf("[Temp] attempt %d/%d: NO RESPONSE (-127) - check DATA wire on GPIO %d and 4.7k resistor (DATA->3.3V). Devices on bus: %d\n",
                          attempt, TEMP_READ_ATTEMPTS, ONE_WIRE_PIN, tempSensor.getDeviceCount());
        } else if (powerOnReset) {
            Serial.printf("[Temp] attempt %d/%d: POWER RESET (85 C) - check VCC and GND wires of the sensor\n",
                          attempt, TEMP_READ_ATTEMPTS);
        } else {
            Serial.printf("[Temp] attempt %d/%d: out of range (%.2f C)\n", attempt, TEMP_READ_ATTEMPTS, t);
        }

        tempSensor.begin();   // re-scan the bus before the next attempt
        delay(100);
    }

    Serial.println("[Temp] DS18B20 error after all attempts.");
    return NAN;
}

float readTds() {
    int raw = readADCAverage(TDS_PIN, 10);

    float voltage = raw * (3.3f / 4095.0f);

    // Temperature compensation using the existing temperature sensor
    float temp = isfinite(gTemperature) ? gTemperature : 25.0f;
    float compensationCoefficient = 1.0f + 0.02f * (temp - 25.0f);
    float compensationVoltage = voltage / compensationCoefficient;

    float tds =
        (133.42f * compensationVoltage * compensationVoltage * compensationVoltage
        - 255.86f * compensationVoltage * compensationVoltage
        + 857.39f * compensationVoltage) * 0.5f;

    if (tds < 0.0f) tds = 0.0f;

    Serial.print("[TDS] ADC: ");
    Serial.print(raw);
    Serial.print(" | Voltage: ");
    Serial.print(voltage, 3);
    Serial.print(" V | TDS: ");
    Serial.print(tds, 1);
    Serial.println(" ppm");

    return tds;
}

// =============================================================================
// ── SAFETY TIMEOUT CHECK ──────────────────────────────────────────────────────
// Called every loop iteration while FILT_RUNNING.
// =============================================================================

void checkPumpSafetyTimeout() {
    if (gFiltState != FILT_RUNNING) return;

    unsigned long elapsedMs   = millis() - gPumpStartMs;
    unsigned long elapsedSecs = elapsedMs / 1000UL;

    // Warning threshold
    if (!gWarnSent && (long)elapsedSecs >= WARN_PUMP_RUNTIME_SECONDS) {
        gWarnSent = true;
        Serial.print("[SAFETY] WARNING: pump has been running for ");
        Serial.print(elapsedSecs);
        Serial.println(" seconds. Approaching maximum runtime.");
    }

    // Hard cutoff
    if ((long)elapsedSecs >= gRuntimeMaxSecs) {
        Serial.print("[SAFETY] TIMEOUT: pump exceeded ");
        Serial.print(gRuntimeMaxSecs);
        Serial.println(" seconds. Forcing pump OFF and entering ERROR state.");
        filtrationError("Safety timeout exceeded");
        // Report error to server
        if (gWifiConnected && gPendingCommandId > 0) {
            reportCommandResult(gPendingCommandId, "failed",
                                "Safety timeout: pump runtime exceeded");
        }
        gPendingCommandId = -1;
    }
}

// =============================================================================
// ── GSM / SMS FUNCTIONS ──────────────────────────────────────────────────────
// =============================================================================

void clearSIM900Buffer() {
    while (SIM900.available()) {
        SIM900.read();
    }
}

bool waitForSIM900(const char* expected, unsigned long timeoutMs) {
    String response = "";
    unsigned long start = millis();

    while (millis() - start < timeoutMs) {
        while (SIM900.available()) {
            char c = SIM900.read();
            response += c;
            Serial.write(c);

            if (response.indexOf(expected) >= 0) {
                return true;
            }
            // Stop waiting as soon as the module reports an error (e.g. +CMS ERROR: 38)
            if (response.indexOf("ERROR") >= 0 && c == '\n') {
                Serial.println();
                Serial.println("[GSM] Module returned an error (see line above).");
                return false;
            }
        }
        // Keep the local pump safety cut-off running, but do NOT poll the
        // website here: one HTTP poll can block up to HTTP_TIMEOUT_MS (8 s),
        // longer than these AT timeouts - and SMS is sent precisely when the
        // server is unreachable, so every poll would time out.
        checkPumpSafetyTimeout();
        delay(10);
    }

    return false;
}

bool sendSMS(const String& message) {
    Serial.println("[GSM] Preparing SMS...");

    clearSIM900Buffer();

    SIM900.println("AT");
    if (!waitForSIM900("OK", 3000)) {
        Serial.println("[GSM] SIM900A did not respond to AT.");
        return false;
    }

    // Ask for readable error reasons (e.g. "+CMS ERROR: ..." instead of plain "ERROR")
    delay(200);
    clearSIM900Buffer();
    SIM900.println("AT+CMEE=2");
    waitForSIM900("OK", 2000);

    bool textMode = false;
    for (int attempt = 0; attempt < 2 && !textMode; attempt++) {
        delay(200);                     // give the module a moment between commands
        clearSIM900Buffer();
        SIM900.println("AT+CMGF=1");
        textMode = waitForSIM900("OK", 3000);
    }
    if (!textMode) {
        Serial.println("[GSM] Failed to enable SMS text mode.");
        return false;
    }
    delay(200);

    SIM900.print("AT+CMGS=\"");
    SIM900.print(ALERT_PHONE_NUMBER);
    SIM900.println("\"");

    if (!waitForSIM900(">", 5000)) {
        Serial.println("[GSM] SMS prompt not received.");
        return false;
    }

    SIM900.print(message);
    SIM900.write(26);   // Ctrl+Z

    // SIM900 datasheet: AT+CMGS can take up to 60 s, longer on weak signal
    Serial.println();
    Serial.println("[GSM] Waiting for network confirmation (up to 60 s)...");
    if (!waitForSIM900("+CMGS:", 60000)) {
        Serial.println("[GSM] SMS sending failed or timed out.");
        return false;
    }

    if (!waitForSIM900("OK", 5000)) {
        Serial.println("[GSM] SMS sent but final OK was not received.");
        return false;
    }

    Serial.println("[GSM] SMS sent successfully.");
    gGsmReady = true;
    return true;
}

// ── GSM diagnostics ──────────────────────────────────────────────────────
// Send one AT command and collect the reply until OK/ERROR or timeout.
String sim900Query(const char* cmd, unsigned long timeoutMs) {
    clearSIM900Buffer();
    SIM900.println(cmd);
    String response = "";
    unsigned long start = millis();
    while (millis() - start < timeoutMs) {
        while (SIM900.available()) {
            response += (char)SIM900.read();
        }
        if (response.indexOf("OK") >= 0 || response.indexOf("ERROR") >= 0) {
            delay(20);   // let any trailing bytes arrive
            while (SIM900.available()) response += (char)SIM900.read();
            break;
        }
        delay(10);
    }
    response.trim();
    return response;
}

// When the module does not answer at 9600 baud on the configured pins, try the
// other common baud rates and the swapped TX/RX order. If found, the module is
// switched back to 9600 (saved with AT&W) and the working pin order is kept.
bool gsmAutoDetect() {
    const long bauds[] = {9600, 115200, 57600, 38400, 19200};
    const int  pinOrders[2][2] = {
        {SIM900_RX_PIN, SIM900_TX_PIN},   // as wired in the code (RX=22, TX=21)
        {SIM900_TX_PIN, SIM900_RX_PIN},   // TX/RX wires swapped
    };

    Serial.println("[GSM] Auto-detect: trying other baud rates and swapped TX/RX...");
    for (int o = 0; o < 2; o++) {
        for (long baud : bauds) {
            SIM900.end();
            SIM900.begin(baud, SERIAL_8N1, pinOrders[o][0], pinOrders[o][1]);
            delay(100);
            sim900Query("AT", 500);                       // wake / auto-baud sync
            if (sim900Query("AT", 800).indexOf("OK") < 0) continue;

            Serial.printf("[GSM] FOUND: baud %ld, ESP32 RX=GPIO %d, TX=GPIO %d\n",
                          baud, pinOrders[o][0], pinOrders[o][1]);
            if (o == 1) {
                Serial.println("[GSM]   -> Your TX/RX wires are swapped. Working anyway (swapped in software).");
                Serial.println("[GSM]      To fix permanently: SIM900A TXD -> GPIO 22, SIM900A RXD -> GPIO 21.");
            }
            if (baud != SIM900_BAUD) {
                sim900Query("AT+IPR=9600", 1000);          // set module to 9600
                sim900Query("AT&W", 1000);                 // save it
                SIM900.end();
                SIM900.begin(SIM900_BAUD, SERIAL_8N1, pinOrders[o][0], pinOrders[o][1]);
                delay(100);
                Serial.println("[GSM]   -> Module was at a different baud; switched and saved to 9600.");
            }
            return true;
        }
    }

    // Nothing answered: restore the configured settings
    SIM900.end();
    SIM900.begin(SIM900_BAUD, SERIAL_8N1, SIM900_RX_PIN, SIM900_TX_PIN);
    Serial.println("[GSM] Auto-detect: no response on any baud rate or pin order.");
    return false;
}

// Checks module, SIM card, signal and network registration.
// Updates gGsmReady (sent to the website as gsm_status).
// verbose=true prints a full report with hints (boot and "gsm" console command).
bool checkGsmStatus(bool verbose) {
    String r = sim900Query("AT", 1500);
    if (r.indexOf("OK") < 0) {
        r = sim900Query("AT", 1500);   // first AT may only wake auto-baud
    }
    if (r.indexOf("OK") < 0 && verbose && gsmAutoDetect()) {
        r = sim900Query("AT", 1500);
    }
    if (r.indexOf("OK") < 0) {
        gGsmReady = false;
        if (verbose) {
            Serial.println("[GSM] Module: NO RESPONSE");
            Serial.println("[GSM]   -> Check SIM900A power (needs its own 5V 2A supply; ESP32 5V pin is too weak)");
            Serial.println("[GSM]   -> Check wiring: SIM900A TXD -> GPIO 22, SIM900A RXD -> GPIO 21, GND shared with ESP32");
            Serial.println("[GSM]   -> Press the module's PWR key if it has one (status LED should blink)");
        }
        return false;
    }
    if (verbose) Serial.println("[GSM] Module: OK");

    r = sim900Query("AT+CPIN?", 2000);
    bool simReady = r.indexOf("READY") >= 0;
    if (verbose) {
        if (simReady) Serial.println("[GSM] SIM card: READY");
        else if (r.indexOf("SIM PIN") >= 0) Serial.println("[GSM] SIM card: PIN LOCKED -> remove the PIN using a phone");
        else Serial.println("[GSM] SIM card: NOT DETECTED -> reinsert the SIM (check orientation)");
    }

    int rssi = 99;
    r = sim900Query("AT+CSQ", 2000);
    int idx = r.indexOf("+CSQ:");
    if (idx >= 0) rssi = r.substring(idx + 5).toInt();
    if (verbose) {
        if (rssi == 99 || rssi == 0) {
            Serial.println("[GSM] Signal: NONE -> attach the antenna / move near a window");
        } else {
            const char* quality = rssi >= 20 ? "excellent" : rssi >= 15 ? "good" : rssi >= 10 ? "fair" : "weak";
            Serial.printf("[GSM] Signal: %d/31 (about %d dBm, %s)\n", rssi, -113 + 2 * rssi, quality);
        }
    }

    r = sim900Query("AT+CREG?", 2000);
    bool registered = r.indexOf(",1") >= 0 || r.indexOf(",5") >= 0;
    if (verbose) {
        if (registered) Serial.println("[GSM] Network: REGISTERED");
        else if (r.indexOf(",2") >= 0) Serial.println("[GSM] Network: SEARCHING... (wait 30-60 s after power-up, then type gsm again)");
        else if (r.indexOf(",3") >= 0) Serial.println("[GSM] Network: DENIED -> SIM may be inactive or not allowed on 2G");
        else Serial.println("[GSM] Network: NOT REGISTERED -> SIM900A needs 2G (GSM 900/1800) coverage from your carrier");
    }

    if (verbose) {
        // SMS service centre number - SMS cannot be sent if this is empty
        r = sim900Query("AT+CSCA?", 2000);
        int s1 = r.indexOf('"');
        int s2 = s1 >= 0 ? r.indexOf('"', s1 + 1) : -1;
        if (s1 >= 0 && s2 > s1 + 1) {
            Serial.println("[GSM] SMS centre: " + r.substring(s1 + 1, s2));
        } else {
            Serial.println("[GSM] SMS centre: NOT SET -> SMS will fail (Smart: AT+CSCA=\"+639180000101\")");
        }
    }

    if (verbose && registered) {
        r = sim900Query("AT+COPS?", 3000);
        int q1 = r.indexOf('"');
        int q2 = q1 >= 0 ? r.indexOf('"', q1 + 1) : -1;
        if (q1 >= 0 && q2 > q1) {
            Serial.println("[GSM] Operator: " + r.substring(q1 + 1, q2));
        }
    }

    gGsmReady = simReady && registered && rssi != 99 && rssi != 0;
    if (verbose) {
        Serial.println(gGsmReady ? "[GSM] RESULT: READY to send SMS"
                                 : "[GSM] RESULT: NOT READY");
    }
    return gGsmReady;
}

// Serial Monitor commands for testing (type then press Enter):
//   gsm  -> run the GSM diagnostic
//   sms  -> send a test SMS to ALERT_PHONE_NUMBER
void handleSerialConsole() {
    static String line = "";
    while (Serial.available()) {
        char c = Serial.read();
        if (c != '\n' && c != '\r') {
            if (line.length() < 32) line += c;
            continue;
        }
        line.trim();
        line.toLowerCase();
        if (line == "gsm") {
            Serial.println("========== GSM DIAGNOSTIC ==========");
            checkGsmStatus(true);
            Serial.println("====================================");
        } else if (line == "sms") {
            Serial.print("[GSM TEST] Sending test SMS to ");
            Serial.println(ALERT_PHONE_NUMBER);
            String msg = "HydroFilt TEST SMS\nGSM module is working.";
            if (isfinite(gPh))         msg += "\npH:" + String(gPh, 2);
            if (isfinite(gTurbidity))  msg += "\nTurb:" + String(gTurbidity, 1);
            if (isfinite(gTemperature)) msg += "\nTemp:" + String(gTemperature, 1) + "C";
            Serial.println(sendSMS(msg) ? "[GSM TEST] Done - check the phone."
                                        : "[GSM TEST] FAILED - type gsm to diagnose.");
        } else if (line == "uart") {
            // Loopback test: unplug the SIM900A wires and put ONE jumper
            // between GPIO 21 and GPIO 22. Anything sent should come back.
            Serial.println("[UART TEST] Jumper GPIO 21 <-> GPIO 22 (SIM900A disconnected)...");
            SIM900.end();
            SIM900.begin(SIM900_BAUD, SERIAL_8N1, SIM900_RX_PIN, SIM900_TX_PIN);
            delay(50);
            clearSIM900Buffer();
            SIM900.print("HYDROFILT");
            String echo = "";
            unsigned long t0 = millis();
            while (millis() - t0 < 500) {
                while (SIM900.available()) echo += (char)SIM900.read();
            }
            if (echo.indexOf("HYDROFILT") >= 0) {
                Serial.println("[UART TEST] PASS - ESP32 GPIO 21/22 work. Problem is the SIM900A wiring/pins.");
            } else {
                Serial.println("[UART TEST] FAIL - nothing came back. Check the jumper is on GPIO 21 and GPIO 22.");
            }
        } else if (line.length() > 0) {
            Serial.println("[CONSOLE] Commands: gsm | sms | uart");
        }
        line = "";
    }
}

#define PH_MIN_LIMIT        6.5f
#define PH_MAX_LIMIT        8.5f
#define TURBIDITY_MAX_LIMIT 5.0f
#define TEMP_MIN_LIMIT      15.0f
#define TEMP_MAX_LIMIT      35.0f

float gPhMinLimit        = PH_MIN_LIMIT;
float gPhMaxLimit        = PH_MAX_LIMIT;
float gTurbidityMaxLimit = TURBIDITY_MAX_LIMIT;
float gTempMinLimit      = TEMP_MIN_LIMIT;
float gTempMaxLimit      = TEMP_MAX_LIMIT;

float gTdsMaxLimit = NAN;
bool gTdsThresholdEnabled = false;
bool gThresholdsPersisted = false;

bool readingsNeedAttention() {
    bool attention = false;

    if (isfinite(gPh)) {
        if (gPh < gPhMinLimit || gPh > gPhMaxLimit) {
            attention = true;
        }
    }

    if (isfinite(gTurbidity)) {
        if (gTurbidity > gTurbidityMaxLimit) {
            attention = true;
        }
    }

    if (isfinite(gTemperature)) {
        if (gTemperature < gTempMinLimit ||
            gTemperature > gTempMaxLimit) {
            attention = true;
        }
    }

    // TDS only participates in alerts when a valid threshold
    // has been configured in the website Settings.
    if (gTdsThresholdEnabled && isfinite(gTds)) {
        if (gTds > gTdsMaxLimit) {
            attention = true;
        }
    }

    return attention;
}

bool sendOfflineWaterAlert() {
    if (!readingsNeedAttention()) {
        return false;
    }

    String message = "HydroFilt ALERT\n";
message += "API offline\n";

if (isfinite(gPh)) {
    message += "pH:" + String(gPh, 2);
    if (gPh < gPhMinLimit || gPh > gPhMaxLimit) {
        message += " OUT";
    }
    message += "\n";
}

if (isfinite(gTurbidity)) {
    message += "Turb:" + String(gTurbidity, 1);
    if (gTurbidity > gTurbidityMaxLimit) {
        message += " OUT";
    }
    message += "\n";
}

if (isfinite(gTemperature)) {
    message += "Temp:" + String(gTemperature, 1) + "C\n";
}

if (isfinite(gTds)) {
    message += "TDS:" + String(gTds, 1) + "ppm\n";
}

    message += "Check water condition.";
    message += "\nManual filtration if needed.";

    Serial.println("[GSM ALERT] Abnormal readings while offline.");
    Serial.println("[GSM ALERT] Message:");
    Serial.println(message);

    return sendSMS(message);
}

// =============================================================================
// ── WI-FI ─────────────────────────────────────────────────────────────────────
// =============================================================================

bool connectWifi() {
    if (WiFi.status() == WL_CONNECTED) {
        return true;
    }

    WiFi.setAutoReconnect(true);
    WiFi.mode(WIFI_STA);
    WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
    lastWifiReconnectMs = millis();   // give this first attempt time before loop() retries

    Serial.println("[WiFi] Connection attempt started.");

    return false;
}

void saveThresholdsToNVS() {
    preferences.begin("hydrofilt", false);

    preferences.putFloat("ph_min", gPhMinLimit);
    preferences.putFloat("ph_max", gPhMaxLimit);
    preferences.putFloat("turb_max", gTurbidityMaxLimit);
    preferences.putFloat("temp_min", gTempMinLimit);
    preferences.putFloat("temp_max", gTempMaxLimit);

    preferences.putBool("tds_enabled", gTdsThresholdEnabled);

    if (gTdsThresholdEnabled && isfinite(gTdsMaxLimit)) {
        preferences.putFloat("tds_max", gTdsMaxLimit);
    }

    preferences.putBool("has_limits", true);

    preferences.end();

    Serial.println("[THRESHOLDS] Limits saved to ESP32 memory.");
}


bool loadThresholdsFromNVS() {
    preferences.begin("hydrofilt", true);

    bool hasSavedLimits = preferences.getBool("has_limits", false);

    if (!hasSavedLimits) {
        preferences.end();

        Serial.println("[THRESHOLDS] No saved limits found. Using firmware defaults.");
        return false;
    }

    gPhMinLimit =
        preferences.getFloat("ph_min", PH_MIN_LIMIT);

    gPhMaxLimit =
        preferences.getFloat("ph_max", PH_MAX_LIMIT);

    gTurbidityMaxLimit =
        preferences.getFloat("turb_max", TURBIDITY_MAX_LIMIT);

    gTempMinLimit =
        preferences.getFloat("temp_min", TEMP_MIN_LIMIT);

    gTempMaxLimit =
        preferences.getFloat("temp_max", TEMP_MAX_LIMIT);

    gTdsThresholdEnabled =
        preferences.getBool("tds_enabled", false);

    if (gTdsThresholdEnabled) {
        gTdsMaxLimit =
            preferences.getFloat("tds_max", NAN);
    } else {
        gTdsMaxLimit = NAN;
    }

    preferences.end();

    Serial.println("[THRESHOLDS] Saved limits loaded from ESP32 memory:");

    Serial.print("  pH: ");
    Serial.print(gPhMinLimit, 2);
    Serial.print(" - ");
    Serial.println(gPhMaxLimit, 2);

    Serial.print("  Turbidity max: ");
    Serial.print(gTurbidityMaxLimit, 2);
    Serial.println(" NTU");

    Serial.print("  Temperature: ");
    Serial.print(gTempMinLimit, 2);
    Serial.print(" - ");
    Serial.print(gTempMaxLimit, 2);
    Serial.println(" C");

    Serial.print("  TDS max: ");

    if (gTdsThresholdEnabled && isfinite(gTdsMaxLimit)) {
        Serial.print(gTdsMaxLimit, 2);
        Serial.println(" ppm");
    } else {
        Serial.println("DISABLED / NOT CONFIGURED");
    }

    gThresholdsPersisted = true;
return true;
}

bool fetchMonitoringThresholds() {
    if (WiFi.status() != WL_CONNECTED) {
        Serial.println("[THRESHOLDS] Wi-Fi not connected. Using stored/fallback limits.");
        return false;
    }

    float oldPhMin        = gPhMinLimit;
    float oldPhMax        = gPhMaxLimit;
    float oldTurbMax      = gTurbidityMaxLimit;
    float oldTempMin      = gTempMinLimit;
    float oldTempMax      = gTempMaxLimit;
    float oldTdsMax       = gTdsMaxLimit;
    bool oldTdsEnabled    = gTdsThresholdEnabled;

    HTTPClient http;
    beginRequest(http, API_URL_THRESHOLDS);
    http.addHeader("Authorization", String("Bearer ") + DEVICE_TOKEN);
    http.setConnectTimeout(3000);
    http.setTimeout(HTTP_TIMEOUT_MS);

    int code = http.GET();
    String resp = http.getString();
    http.end();

    Serial.print("[THRESHOLDS] HTTP ");
    Serial.print(code);
    Serial.print(" | ");
    Serial.println(resp);

    if (code != 200) {
        Serial.println("[THRESHOLDS] Failed to retrieve limits.");
        return false;
    }

    JsonDocument doc;

    if (deserializeJson(doc, resp) != DeserializationError::Ok) {
        Serial.println("[THRESHOLDS] Invalid JSON response.");
        return false;
    }

    if (!(doc["success"] | false)) {
        Serial.println("[THRESHOLDS] API returned success=false.");
        return false;
    }

    JsonObject thresholds = doc["thresholds"];

    if (thresholds.isNull()) {
        Serial.println("[THRESHOLDS] No thresholds object received.");
        return false;
    }

    // pH minimum
    if (!thresholds["ph_min"].isNull()) {
        float value = thresholds["ph_min"].as<float>();
        if (isfinite(value) && value >= 0.0f && value <= 14.0f) {
            gPhMinLimit = value;
        }
    }

    // pH maximum
    if (!thresholds["ph_max"].isNull()) {
        float value = thresholds["ph_max"].as<float>();
        if (isfinite(value) && value >= 0.0f && value <= 14.0f) {
            gPhMaxLimit = value;
        }
    }

    // Turbidity maximum
    if (!thresholds["turbidity_before_max"].isNull()) {
        float value = thresholds["turbidity_before_max"].as<float>();
        if (isfinite(value) && value >= 0.0f) {
            gTurbidityMaxLimit = value;
        }
    }

    // Temperature minimum
    if (!thresholds["temp_min"].isNull()) {
        float value = thresholds["temp_min"].as<float>();
        if (isfinite(value)) {
            gTempMinLimit = value;
        }
    }

    // Temperature maximum
    if (!thresholds["temp_max"].isNull()) {
        float value = thresholds["temp_max"].as<float>();
        if (isfinite(value)) {
            gTempMaxLimit = value;
        }
    }

    // TDS maximum is optional.
    // null = TDS is monitored but does not currently generate threshold alerts.
    if (!thresholds["tds_max"].isNull()) {
        float value = thresholds["tds_max"].as<float>();

        if (isfinite(value) && value >= 0.0f) {
            gTdsMaxLimit = value;
            gTdsThresholdEnabled = true;
        } else {
            gTdsMaxLimit = NAN;
            gTdsThresholdEnabled = false;
        }
    } else {
        gTdsMaxLimit = NAN;
        gTdsThresholdEnabled = false;
    }

    Serial.println("[THRESHOLDS] Monitoring limits updated:");

    Serial.print("  pH: ");
    Serial.print(gPhMinLimit, 2);
    Serial.print(" - ");
    Serial.println(gPhMaxLimit, 2);

    Serial.print("  Turbidity max: ");
    Serial.print(gTurbidityMaxLimit, 2);
    Serial.println(" NTU");

    Serial.print("  Temperature: ");
    Serial.print(gTempMinLimit, 2);
    Serial.print(" - ");
    Serial.print(gTempMaxLimit, 2);
    Serial.println(" C");

    Serial.print("  TDS max: ");
    if (gTdsThresholdEnabled) {
        Serial.print(gTdsMaxLimit, 2);
        Serial.println(" ppm");
    } else {
        Serial.println("DISABLED / NOT CONFIGURED");
    }

    bool thresholdsChanged =
    fabsf(oldPhMin   - gPhMinLimit)        > 0.001f ||
    fabsf(oldPhMax   - gPhMaxLimit)        > 0.001f ||
    fabsf(oldTurbMax - gTurbidityMaxLimit) > 0.001f ||
    fabsf(oldTempMin - gTempMinLimit)      > 0.001f ||
    fabsf(oldTempMax - gTempMaxLimit)      > 0.001f ||
    oldTdsEnabled != gTdsThresholdEnabled;

if (gTdsThresholdEnabled && oldTdsEnabled) {
    if (!isfinite(oldTdsMax) ||
        fabsf(oldTdsMax - gTdsMaxLimit) > 0.001f) {
        thresholdsChanged = true;
    }
}

if (!gThresholdsPersisted || thresholdsChanged) {
    saveThresholdsToNVS();
    gThresholdsPersisted = true;
} else {
    Serial.println("[THRESHOLDS] No changes; NVS write skipped.");
}

return true;
}

// =============================================================================
// ── API: SENSOR DATA SUBMISSION ───────────────────────────────────────────────
// =============================================================================

bool sendSensorData() {
    if (WiFi.status() != WL_CONNECTED) {
        Serial.println("[API] Wi-Fi not connected. Skipping sensor send.");
        return false;
    }

    JsonDocument doc;
    doc["device_id"] = DEVICE_LABEL;

    if (isfinite(gPh)) doc["pH"] = gPh;
    else doc["pH"] = nullptr;
    if (isfinite(gTurbidity)) doc["turbidity_before"] = gTurbidity;
    else doc["turbidity_before"] = nullptr;
    if (isfinite(gTemperature)) doc["temperature"] = gTemperature;
    else doc["temperature"] = nullptr;
    if (isfinite(gTds)) doc["tds"] = gTds;
    else doc["tds"] = nullptr;

    if (gReadingTimestamp.length() > 0) doc["recorded_at"] = gReadingTimestamp;

    // Send the FSM-derived filtration_status string
    doc["filtration_status"] = filtStateToApi(gFiltState);
    doc["normal_pump_status"] = gNormalPumpOn ? "on" : "off";
    doc["wifi_status"]       = 1;
    doc["gsm_status"]        = gGsmReady ? 1 : 0;

    String payload;
    serializeJson(doc, payload);
    Serial.printf("[API] Sending pH=%.2f, turbidity=%.1f NTU, temperature=%.1f C\n",
                  gPh, gTurbidity, gTemperature);
    Serial.println("[API] JSON: " + payload);

    HTTPClient http;
    beginRequest(http, SERVER_URL);
    http.addHeader("Content-Type",  "application/json");
    http.addHeader("Authorization", String("Bearer ") + DEVICE_TOKEN);
    http.setConnectTimeout(3000);
    http.setTimeout(HTTP_TIMEOUT_MS);

    int code = http.POST(payload);
    String resp = http.getString();
    http.end();

    Serial.print("[API] Sensor → HTTP "); Serial.print(code);
    Serial.print(" | "); Serial.println(resp);

    if (code != 200) return false;

    JsonDocument res;
    if (deserializeJson(res, resp) != DeserializationError::Ok) return false;
    return res["success"] | false;
  }

// =============================================================================
// ── API: POLL FOR PENDING COMMAND ─────────────────────────────────────────────
// =============================================================================

void pollForCommand() {
    if (WiFi.status() != WL_CONNECTED) return;

    // Don't poll if we are mid-execution (RUNNING or STOPPING)
    // Exception: STOPPING needs to eventually become COMPLETED — but that's
    // driven by receiving a pump_off command or the result report, not by polling.
    if (gFiltState == FILT_STOPPING) return;

    HTTPClient http;
    beginRequest(http, API_URL_CMD_POLL);
    http.addHeader("Authorization", String("Bearer ") + DEVICE_TOKEN);
    http.setConnectTimeout(3000);
    http.setTimeout(HTTP_TIMEOUT_MS);

    int code = http.GET();
    String resp = http.getString();
    http.end();

    Serial.print("[CMD] Poll → HTTP "); Serial.print(code);
    Serial.print(" | "); Serial.println(resp);

    if (code != 200) return;

    JsonDocument doc;
    if (deserializeJson(doc, resp) != DeserializationError::Ok) return;
    if (!(doc["success"] | false)) return;

    // No command pending
    if (doc["command"].isNull()) return;

    String cmd       = doc["command"].as<String>();
    int    commandId = doc["command_id"] | -1;

    // Update runtime limit from server value if provided
    int serverMax = doc["max_runtime_secs"] | 0;
    if (serverMax > 0) gRuntimeMaxSecs = serverMax;

    Serial.print("[CMD] Received command: "); Serial.print(cmd);
    Serial.print(" (id="); Serial.print(commandId); Serial.println(")");

    // ── Execute the command ────────────────────────────────────────────────
    bool execSuccess = true;
    String resultNote = "OK";

if (cmd == "pump_on") {
    if (gFiltState == FILT_ERROR) {
        execSuccess = false;
        resultNote = "Filtration safety error. Reset required.";

    } else if (digitalRead(MANUAL_SWITCH_PIN) == LOW) {
        execSuccess = false;
        resultNote = "Physical switch is ON. Use physical switch for filtration control.";

    } else if (gFiltState == FILT_RUNNING) {
        resultNote = "Already running";

    } else {
        filtrationStart(commandId);
    }

} else if (cmd == "pump_off") {
    if (digitalRead(MANUAL_SWITCH_PIN) == LOW) {
        execSuccess = false;
        resultNote = "Turn OFF physical switch first";

    } else if (gFiltState == FILT_IDLE ||
               gFiltState == FILT_COMPLETED ||
               gFiltState == FILT_ERROR) {
        resultNote = "Already stopped";

    } else {
        filtrationStop(commandId);
        filtrationComplete();
    }

} else if (cmd == "normal_pump_on") {
    if (gFiltState == FILT_ERROR) {
        execSuccess = false;
        resultNote = "Safety error. Reset required.";

    } else if (digitalRead(MANUAL_SWITCH_PIN) == LOW) {
        execSuccess = false;
        resultNote = "Turn OFF physical filtration switch first";

    } else if (gFiltState == FILT_RUNNING) {
        execSuccess = false;
        resultNote = "Stop filtration before starting normal pump";

    } else if (gNormalPumpOn) {
        resultNote = "Normal pump already running";

    } else {
        setNormalPump(true);
        resultNote = "Normal pump started";
    }

} else if (cmd == "normal_pump_off") {
    if (!gNormalPumpOn) {
        resultNote = "Normal pump already stopped";
    } else {
        setNormalPump(false);
        resultNote = "Normal pump stopped";
    }

} else {
    execSuccess = false;
    resultNote = "Unknown command: " + cmd;

    Serial.print("[CMD] Unknown command received: ");
    Serial.println(cmd);
}

    // ── Report result back to server ──────────────────────────────────────
    if (commandId > 0) {
        String status = execSuccess ? "executed" : "failed";
        reportCommandResult(commandId, status.c_str(), resultNote.c_str());
        if (execSuccess) gPendingCommandId = -1;
    }
}

// =============================================================================
// ── API: REPORT COMMAND RESULT ────────────────────────────────────────────────
// =============================================================================

void reportCommandResult(int commandId, const char* status, const char* resultNote) {
    if (WiFi.status() != WL_CONNECTED) {
        Serial.println("[CMD] Wi-Fi down — cannot report command result.");
        return;
    }

    JsonDocument doc;
    doc["command_id"]        = commandId;
    doc["status"]            = status;
    doc["result_note"]       = resultNote;
    doc["normal_pump_status"] = gNormalPumpOn ? "on" : "off";
    doc["pump_state"]        = (gFiltState == FILT_RUNNING) ? "on" : "off";
    doc["filtration_status"] = filtStateToApi(gFiltState);

    String payload;
    serializeJson(doc, payload);
    Serial.println("[CMD] Reporting result: " + payload);

    HTTPClient http;
    beginRequest(http, API_URL_CMD_RESULT);
    http.addHeader("Content-Type",  "application/json");
    http.addHeader("Authorization", String("Bearer ") + DEVICE_TOKEN);
    http.setConnectTimeout(3000);
    http.setTimeout(HTTP_TIMEOUT_MS);

    int code = http.POST(payload);
    String resp = http.getString();
    http.end();

    Serial.print("[CMD] Result → HTTP "); Serial.print(code);
    Serial.print(" | "); Serial.println(resp);
}

// =============================================================================
// ── OFFLINE SD LOGGING ────────────────────────────────────────────────────────
// =============================================================================

bool sendStoredReading(float ph, float turbidity, float temperature, float tds,
                       const String& filtrationStatus,
                       const String& recordedAt) {

    if (WiFi.status() != WL_CONNECTED) {
        return false;
    }

    // Leave time for the next live sample while replaying a large SD backlog.
    unsigned long elapsed = millis() - lastReadingMs;
    if (elapsed >= READING_INTERVAL_MS - 500UL) return false;
    unsigned long syncTimeout = READING_INTERVAL_MS - elapsed - 500UL;
    if (syncTimeout > HTTP_TIMEOUT_MS) syncTimeout = HTTP_TIMEOUT_MS;

    JsonDocument doc;
doc["device_id"] = DEVICE_LABEL;
if (isfinite(ph)) doc["pH"] = ph;
else doc["pH"] = nullptr;
if (isfinite(turbidity)) doc["turbidity_before"] = turbidity;
else doc["turbidity_before"] = nullptr;
if (isfinite(tds)) doc["tds"] = tds;
else doc["tds"] = nullptr;
if (isfinite(temperature)) doc["temperature"] = temperature;
else doc["temperature"] = nullptr;
doc["filtration_status"] = filtrationStatus;

if (recordedAt.length() > 0) {
    doc["recorded_at"] = recordedAt;
}

doc["wifi_status"] = 1;
doc["gsm_status"] = gGsmReady ? 1 : 0;
doc["source"] = "sd_sync";

    String payload;
    serializeJson(doc, payload);

    HTTPClient http;
    beginRequest(http, SERVER_URL);
    http.addHeader("Content-Type", "application/json");
    http.addHeader("Authorization", String("Bearer ") + DEVICE_TOKEN);
    http.setTimeout(static_cast<uint16_t>(syncTimeout));

    int code = http.POST(payload);
    String resp = http.getString();
    http.end();

    Serial.print("[SD SYNC] HTTP ");
    Serial.print(code);
    Serial.print(" | ");
    Serial.println(resp);

    if (code != 200) {
        return false;
    }

    JsonDocument res;
    if (deserializeJson(res, resp) != DeserializationError::Ok) {
        return false;
    }

    return res["success"] | false;
}

String getCurrentTimestamp() {
    struct tm timeinfo;

    if (!getLocalTime(&timeinfo, 1000)) {
        return "";
    }

    char buffer[20];

    strftime(buffer, sizeof(buffer),
             "%Y-%m-%dT%H:%M:%S",
             &timeinfo);

    return String(buffer);
}

void saveOfflineReading(float ph, float turbidity, float temperature, float tds, const char* filtrationStatus) {
    if (!SD_CARD_ENABLED) {
        return;   // SD module removed - nothing to log
    }
    if (!gSdReady) {
        Serial.println("[SD] Offline log skipped: SD not ready.");
        return;
    }

    File file = SD.open("/offline_readings.csv", FILE_APPEND);

    if (!file) {
        Serial.println("[SD] Failed to open offline_readings.csv");
        return;
    }

    String timestamp = gReadingTimestamp;

    // Column 1: original measurement timestamp
    file.print(timestamp);
    file.print(",");

    // Column 2: pH
    if (isfinite(ph)) file.print(ph, 2);
    file.print(",");

    // Column 3: turbidity
    if (isfinite(turbidity)) file.print(turbidity, 2);
    file.print(",");

    // Column 4: temperature
    if (isfinite(temperature)) file.print(temperature, 2);
    file.print(",");

    // Column 5: TDS
    if (isfinite(tds)) file.print(tds, 2);
    file.print(",");

    // Column 6: filtration status
    file.println(filtrationStatus);

    file.close();

    if (timestamp.length() > 0) {
        Serial.println("[SD] Offline reading saved with timestamp: " + timestamp);
    } else {
        Serial.println("[SD] Offline reading saved, but timestamp was unavailable.");
    }
}

// Empty/legacy nan fields remain unavailable, while an actual "0" stays zero.
float parseStoredSensor(String value) {
    value.trim();
    char* end = nullptr;
    float parsed = strtof(value.c_str(), &end);
    return end != value.c_str() && *end == '\0' && isfinite(parsed) ? parsed : NAN;
}

void syncOfflineReadings() {
    if (!gSdReady || WiFi.status() != WL_CONNECTED) {
        return;
    }

    if (!SD.exists("/offline_readings.csv")) {
      Serial.println("[SD SYNC] No offline_readings.csv found.");
     return;
    }

    Serial.println("[SD SYNC] offline_readings.csv found.");

    File source = SD.open("/offline_readings.csv", FILE_READ);

    if (!source) {
        Serial.println("[SD SYNC] Failed to open offline readings.");
        return;
    }

    SD.remove("/offline_remaining.csv");
    File remaining = SD.open("/offline_remaining.csv", FILE_WRITE);

    if (!remaining) {
        Serial.println("[SD SYNC] Failed to create temporary file.");
        source.close();
        return;
    }

    Serial.println("[SD SYNC] Starting offline reading sync...");

    int synced = 0;
    int remainingCount = 0;
    bool uploadFailed = false;

    while (source.available()) {
        servicePumpCommands();
        String line = source.readStringUntil('\n');
        line.trim();

        if (line.length() == 0) {
            continue;
        }

int c1 = line.indexOf(',');
int c2 = line.indexOf(',', c1 + 1);
int c3 = line.indexOf(',', c2 + 1);
int c4 = line.indexOf(',', c3 + 1);
int c5 = line.indexOf(',', c4 + 1);

if (c1 < 0 || c2 < 0 || c3 < 0 || c4 < 0 || c5 < 0) {
    remaining.println(line);
    remainingCount++;
    continue;
}

String recordedAt = line.substring(0, c1);
float ph = parseStoredSensor(line.substring(c1 + 1, c2));
float turbidity = parseStoredSensor(line.substring(c2 + 1, c3));
float temperature = parseStoredSensor(line.substring(c3 + 1, c4));
float tds = parseStoredSensor(line.substring(c4 + 1, c5));
String filtrationStatus = line.substring(c5 + 1);

recordedAt.trim();
filtrationStatus.trim();

// Preserve undated legacy rows for recovery without blocking valid timestamped rows.
if (recordedAt.length() == 0) {
    remaining.println(line);
    remainingCount++;
    continue;
}

if (!uploadFailed &&
    sendStoredReading(ph, turbidity, temperature, tds, filtrationStatus, recordedAt)) {

            synced++;
            Serial.println("[SD SYNC] Offline reading uploaded.");

        } else {
            uploadFailed = true;
            remaining.println(line);
            remainingCount++;
        }
    }

    source.close();
    remaining.close();

    SD.remove("/offline_readings.csv");

    if (remainingCount > 0) {
        SD.rename("/offline_remaining.csv", "/offline_readings.csv");
    } else {
        SD.remove("/offline_remaining.csv");
    }

    Serial.printf("[SD SYNC] Finished. Uploaded: %d | Remaining: %d\n",
                  synced, remainingCount);
}

// =============================================================================
// ── SETUP ─────────────────────────────────────────────────────────────────────
// =============================================================================

void setup() {
    Serial.begin(115200);
    delay(2000);

    Serial.println("=== HYDROFILT ESP32 STARTING ===");

    // ── SIM900A GSM ───────────────────────────────────────────────────────
    SIM900.begin(SIM900_BAUD, SERIAL_8N1, SIM900_RX_PIN, SIM900_TX_PIN);
    delay(5000);

    Serial.println("[GSM] SIM900A serial initialized.");
    checkGsmStatus(true);
    Serial.println("[GSM] Tip: type 'gsm' (diagnose) or 'sms' (send test SMS) in the Serial Monitor.");

    // ── MicroSD Card ─────────────────────────────────────────────────────
#if !SD_CARD_ENABLED
    gSdReady = false;
    Serial.println("[SD] Disabled in firmware (SD_CARD_ENABLED = false). Offline readings are not stored.");
#else
    sdSPI.begin(SD_SCK, SD_MISO, SD_MOSI, SD_CS);

    if (!SD.begin(SD_CS, sdSPI)) {
    gSdReady = false;
    Serial.println("[SD] Initialization failed.");
} else {
    gSdReady = true;
    Serial.println("[SD] Initialization successful.");

    uint8_t cardType = SD.cardType();

    if (cardType == CARD_NONE) {
        Serial.println("[SD] No SD card detected.");
    } else {
        Serial.println("[SD] SD card detected.");
    }
}
#endif

    Serial.println("==============================================");
    Serial.println("  HydroFilt ESP32 Firmware v1.1");
    Serial.println("==============================================");

#if PUMP_TEST_MODE
    Serial.println("[CONFIG] * PUMP TEST MODE IS ENABLED *");
    Serial.println("[CONFIG] GPIO pump output will NOT be driven.");
    Serial.println("[CONFIG] Change PUMP_TEST_MODE to false after wiring verification.");
#else
    Serial.println("[CONFIG] Pump test mode: DISABLED (real pump active).");
#endif

    // ── SAFETY FIRST: configure pump pin and ensure pump is OFF ──────────
// Set the OFF level BEFORE enabling the outputs, honouring relay polarity,
// so an active-LOW relay never clicks on for a moment during boot.
const uint8_t pumpOffLevel = PUMP_ACTIVE_LOW ? HIGH : LOW;
digitalWrite(FILTRATION_PUMP_PIN, pumpOffLevel);
digitalWrite(NORMAL_PUMP_PIN, pumpOffLevel);
pinMode(FILTRATION_PUMP_PIN, OUTPUT);
pinMode(NORMAL_PUMP_PIN, OUTPUT);

emergencyPumpOff("startup initialisation");   // ensures filtration pump is off from boot
gFiltState = FILT_IDLE;

    // ── Sensors ───────────────────────────────────────────────────────────
    // DS18B20 needs a pull-up on its DATA line. Normally a 4.7k resistor to
    // 3.3V; without one, use the ESP32's internal pull-up (~45k, weaker but
    // works for one sensor on a short cable). Harmless if a resistor IS fitted.
    // Must run after the global OneWire constructor (which sets plain INPUT).
    pinMode(ONE_WIRE_PIN, INPUT_PULLUP);
    // No-resistor workaround: jumper these spare pins to the same DATA line.
    // Their internal pull-ups combine in parallel (4 x ~45k ≈ 11k) for a
    // stronger pull-up. Kept as inputs, so they never drive the bus.
    for (int p : TEMP_PULLUP_HELPER_PINS) {
        pinMode(p, INPUT_PULLUP);
    }
    delay(10);
    tempSensor.begin();

    pinMode(MANUAL_SWITCH_PIN, INPUT_PULLUP);

    analogSetAttenuation(ADC_11db);
    analogReadResolution(12);

    Serial.print("[Temp] DS18B20 devices found: ");
    Serial.println(tempSensor.getDeviceCount());
    if (tempSensor.getDeviceCount() == 0) {
        Serial.println("[Temp] WARNING: no DS18B20 detected on GPIO 4 - check DATA wire and 4.7k pull-up resistor.");
    }
    Serial.print("[Temp] Power mode: ");
    Serial.println(tempSensor.isParasitePowerMode()
                   ? "PARASITE (VCC wire not connected to 3.3V!)"
                   : "normal (VCC connected)");
    tempSensor.setWaitForConversion(true);   // block until the conversion is finished

// ── Load last saved monitoring thresholds ────────────────────────────
loadThresholdsFromNVS();

 // ── Wi-Fi ─────────────────────────────────────────────────────────────
gWifiConnected = connectWifi();

// ── Load monitoring thresholds from website ─────────────────────────
if (gWifiConnected) {
    fetchMonitoringThresholds();
    lastThresholdRefreshMs = millis();
}

// ── NTP Time Sync ─────────────────────────────────────────────────────
if (gWifiConnected) {
    configTime(GMT_OFFSET_SEC, DAYLIGHT_OFFSET_SEC, NTP_SERVER);

    struct tm timeinfo;

    if (getLocalTime(&timeinfo)) {
        Serial.printf("[TIME] Synchronized: %04d-%02d-%02d %02d:%02d:%02d\n",
                      timeinfo.tm_year + 1900,
                      timeinfo.tm_mon + 1,
                      timeinfo.tm_mday,
                      timeinfo.tm_hour,
                      timeinfo.tm_min,
                      timeinfo.tm_sec);
    } else {
        Serial.println("[TIME] NTP synchronization failed.");
    }
}

// Force immediate first reading
lastReadingMs = millis() - READING_INTERVAL_MS;
lastCmdPollMs = millis() - COMMAND_POLL_INTERVAL_MS;

    Serial.println("[Setup] Initialisation complete. Entering main loop.");
}

// =============================================================================
// ── MAIN LOOP ─────────────────────────────────────────────────────────────────
// =============================================================================

// Service commands between slower sensor/network operations, without concurrent relay writes.
void servicePumpCommands() {
    static bool servicing = false;
    if (servicing) return;
    servicing = true;
    checkPumpSafetyTimeout();
    if (millis() - lastCmdPollMs >= COMMAND_POLL_INTERVAL_MS) {
        lastCmdPollMs = millis();
        pollForCommand();
        lastCmdPollMs = millis();
    }
    servicing = false;
}

void loop() {
    unsigned long now = millis();

    servicePumpCommands();
    handleSerialConsole();

    // Periodic quiet GSM health check (feeds gsm_status on the website)
    static unsigned long lastGsmCheckMs = 0;
    if (millis() - lastGsmCheckMs >= GSM_STATUS_CHECK_INTERVAL_MS) {
        lastGsmCheckMs = millis();
        checkGsmStatus(false);
    }
    now = millis();

    static int lastSwitchState = LOW;
    static bool switchInitialized = false;
    static bool manualFiltrationActive = false;
    static bool manualSwitchResetRequired = false;
    static unsigned long manualResetStartMs = 0;

int switchState = digitalRead(MANUAL_SWITCH_PIN);

if (!switchInitialized) {
    switchInitialized = true;
    lastSwitchState = switchState;

    if (switchState == LOW) {
        manualSwitchResetRequired = true;
        manualFiltrationActive = false;
        Serial.println("[SAFETY] Switch ON at startup. Turn OFF before starting filtration.");
    }
}

if (switchState != lastSwitchState) {
    lastSwitchState = switchState;

if (switchState == LOW) {
    manualFiltrationActive = true;

    if (!manualSwitchResetRequired &&
    switchInitialized &&
    (gFiltState == FILT_IDLE ||
     gFiltState == FILT_COMPLETED)) {

    filtrationStart(-1);
}

    Serial.println("[MANUAL SWITCH] ON");
} else {
    manualFiltrationActive = false;

    if (gFiltState == FILT_RUNNING) {
        filtrationStop(-1);
        filtrationComplete();
    }

    if (gFiltState == FILT_ERROR) {
        manualSwitchResetRequired = true;
        manualResetStartMs = millis();
        Serial.println("[SAFETY] Pump locked. Manual reset required.");
    }

    Serial.println("[MANUAL SWITCH] OFF");
}
}

    // ── Wi-Fi watchdog ────────────────────────────────────────────────────
if (WiFi.status() != WL_CONNECTED) {
    bool wasConnected = gWifiConnected;
    gWifiConnected    = false;

    if (wasConnected) {
        Serial.println("[WiFi] Connection lost. Local safety timeout is active.");
    }

if (lastWifiReconnectMs == 0 ||
    now - lastWifiReconnectMs >= WIFI_RECONNECT_INTERVAL_MS) {

    lastWifiReconnectMs = now;

    Serial.println("[WiFi] Reconnecting...");
    gWifiConnected = false;
WiFi.mode(WIFI_STA);
WiFi.begin(WIFI_SSID, WIFI_PASSWORD);

lastWifiReconnectMs = millis();
}

    // After Wi-Fi recovery, reload the latest sensor limits
    // configured in the HydroFilt website.


} else {
    if (!gWifiConnected) {
        Serial.print("[WiFi] Connected. IP: ");
        Serial.println(WiFi.localIP());
        fetchMonitoringThresholds();
lastThresholdRefreshMs = millis();
    }

    gWifiConnected = true;
}

if (gFiltState == FILT_ERROR) {
    manualSwitchResetRequired = true;

    if (digitalRead(MANUAL_SWITCH_PIN) == HIGH) {
        if (manualResetStartMs == 0) {
            manualResetStartMs = millis();
        }
    } else {
        manualResetStartMs = 0;
    }
}

if (gFiltState == FILT_ERROR &&
    digitalRead(MANUAL_SWITCH_PIN) == HIGH &&
    manualResetStartMs != 0 &&
    millis() - manualResetStartMs >= 5000) {

      setPump(false);
setNormalPump(false);

    manualResetStartMs = 0;

    gFiltState = FILT_IDLE;
manualSwitchResetRequired = false;
manualFiltrationActive = false;
lastSwitchState = HIGH;

    Serial.println("[SAFETY] Physical switch reset condition met.");
}

    // ── Sensor reading + API send ─────────────────────────────────────────
    if (now - lastReadingMs >= READING_INTERVAL_MS) {
        lastReadingMs = now;

        Serial.println("---------- Reading sensors ----------");
        gPh          = readPh();
        gTurbidity   = readTurbidity(TURBIDITY_PIN);
        gTemperature = readTemperature();
        gTds         = readTds();
        gReadingTimestamp = getCurrentTimestamp();

        if (isfinite(gPh)) Serial.printf("[pH]        %.2f\n", gPh);
        else Serial.println("[pH]        INVALID");

        if (isfinite(gTurbidity)) Serial.printf("[Turbidity] %.1f NTU\n", gTurbidity);
        else Serial.println("[Turbidity] INVALID");

        if (isfinite(gTemperature)) Serial.printf("[Temp]      %.1f C\n", gTemperature);
        else Serial.println("[Temp]      INVALID");

        if (isfinite(gTds)) Serial.printf("[TDS]       %.1f ppm\n", gTds);
        else Serial.println("[TDS]       INVALID");

        Serial.printf("[FSM state]  %s\n", filtStateNames[gFiltState]);

      servicePumpCommands();
      gLastSendOk = sendSensorData();
      servicePumpCommands();
        Serial.println(gLastSendOk ? "[API] Sensor data sent." : "[API] Sensor send failed.");

      // Count consecutive failures so a single Wi-Fi/hotspot hiccup is not
      // treated as "server offline" (which would trigger an SMS).
      if (gLastSendOk) {
          gSendFailStreak = 0;
      } else if (gSendFailStreak < 1000) {
          gSendFailStreak++;
      }

      if (gLastSendOk) {
    // API is reachable again — try to upload readings saved while offline.
    syncOfflineReadings();

    // Reset GSM offline alert state.
    // A future new outage can trigger a fresh SMS immediately.
    if (gOfflineAlertSent) {
        Serial.println("[GSM ALERT] API recovered. Offline alert state reset.");
        gOfflineAlertSent = false;
        gLastGsmAlertMs = 0;
    }
}

if (!gLastSendOk) {
        const char* sdFiltrationStatus =
          (gFiltState == FILT_RUNNING || gFiltState == FILT_STOPPING)
          ? "on"
          : "off";

        // Save reading to MicroSD while API/internet is unavailable
        saveOfflineReading(
            gPh,
            gTurbidity,
            gTemperature,
            gTds,
            sdFiltrationStatus
        );

// Send GSM alert if any available sensor reading needs attention.
// Invalid/missing sensors do not block the other valid sensors.
// Only after the server has been unreachable for several readings in a row.
if (readingsNeedAttention() && gSendFailStreak < SMS_OFFLINE_MIN_FAILURES) {
    Serial.printf("[GSM ALERT] Send failed %d/%d in a row - waiting before treating server as offline.\n",
                  gSendFailStreak, SMS_OFFLINE_MIN_FAILURES);
}
if (readingsNeedAttention() && gSendFailStreak >= SMS_OFFLINE_MIN_FAILURES) {

    unsigned long currentMs = millis();

    bool cooldownExpired =
        (currentMs - gLastGsmAlertMs >= GSM_ALERT_COOLDOWN_MS);

    // First abnormal offline alert OR cooldown has expired
    if (!gOfflineAlertSent || cooldownExpired) {

        if (sendOfflineWaterAlert()) {
            gOfflineAlertSent = true;
            gLastGsmAlertMs = currentMs;

            Serial.println("[GSM ALERT] Offline water alert sent.");
        } else {
            Serial.println("[GSM ALERT] Failed to send offline water alert.");
        }

    } else {
        Serial.println("[GSM ALERT] Alert already sent. Cooldown active.");
    }
}

if (SD_CARD_ENABLED &&
    (!isfinite(gPh) ||
     !isfinite(gTurbidity) ||
     !isfinite(gTemperature) ||
     !isfinite(gTds))) {

    Serial.println("[SD] One or more sensor values are missing/invalid; empty fields were preserved.");
}
}
    }

// ── Periodically refresh monitoring limits from website ──────────────
if (gWifiConnected &&
    now - lastThresholdRefreshMs >= THRESHOLD_REFRESH_INTERVAL_MS) {

    lastThresholdRefreshMs = now;

    Serial.println("[THRESHOLDS] Periodic refresh...");
    fetchMonitoringThresholds();
}

    delay(10);   // Yield without adding 100 ms to each command check
}

// =============================================================================
// ── CURRENT WIRING SUMMARY ────────────────────────────────────────────────────
// =============================================================================
//
// Pump relay IN   -> GPIO26
//
// SIM900A TX      -> GPIO22   // ESP32 RX
// SIM900A RX      -> GPIO21   // ESP32 TX
//
// Turbidity       -> GPIO34
// pH              -> GPIO35
// TDS             -> GPIO33
// DS18B20         -> GPIO4
//
// MicroSD:
// CS              -> GPIO5
// SCK             -> GPIO18
// MISO            -> GPIO19
// MOSI            -> GPIO32
//
// Physical switch -> GPIO27   // reserved for manual filtration control
//
// All modules must share common GND.
// Pump must use its own appropriate power source through the relay.
// =============================================================================