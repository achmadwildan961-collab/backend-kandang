// POULTRIQ NodeMCU ESP8266 OUTDOOR — firmware Phase E compatible.
// AHT20 temperature/RH + BH1750 lux + LCD, MQTT V1 telemetry.
// V2/V2.1 display/session support is available only when enabled by an APPROVED
// backend staging contract. Existing config.local.h is preserved byte-for-byte.
// No relay GPIO is controlled from the outdoor board.
#if !defined(POULTRIQ_EXAMPLE_ONLY) && __has_include("config.local.h")
#include "config.local.h"
#endif
#include "config.example.h"
#include <PoultriqArduino.h>
#include <LiquidCrystal_PCF8574.h>
// Read-only lab peer bridge; existing sensor MQTT telemetry remains untouched.
#if FW_NETWORK_ENABLED && FW_DEVELOPMENT && !FW_MQTT_TLS
#define POULTRIQ_PEER_LAB 1
#include "PeerTelemetryMirror.h"
#else
#define POULTRIQ_PEER_LAB 0
#endif

#if !defined(ESP8266)
#error "This sketch requires NodeMCU ESP8266."
#endif

namespace outdoor {
static_assert((FW_LCD_COLUMNS == 16 && FW_LCD_ROWS == 2) ||
                  (FW_LCD_COLUMNS == 20 && FW_LCD_ROWS == 4),
              "Supported LCD geometry: 16x2 or 20x4");
static_assert(FW_AHT20_ADDRESS == 0x38, "AHT20 address must be 0x38");
static_assert(FW_BH1750_ADDRESS == 0x23 || FW_BH1750_ADDRESS == 0x5c,
              "BH1750 address depends on ADDR pin");
static_assert(FW_I2C_SDA != FW_I2C_SCL, "SDA and SCL must be different pins");

poultry::Runtime runtime(poultry::Board::Outdoor);
poultry::WireBus bus;
poultry::Aht20<poultry::WireBus> aht(bus, FW_AHT20_ADDRESS);
poultry::Bh1750<poultry::WireBus> light(bus, FW_BH1750_ADDRESS);
LiquidCrystal_PCF8574 lcd(FW_LCD_ADDRESS);
poultry::Batch batch, last;
#if POULTRIQ_PEER_LAB
poultriq_peer::Mirror peerMean(true); // exact Indoor V1 telemetry subscription
poultriq_peer::Preview previewLight = poultriq_peer::Preview::Unknown;
#endif
uint32_t lastBatch = 0, lcdAt = 0, lcdRetry = 0, statusAt = 0;
bool collecting = false, ahtDone = false, lightDone = false, lcdReady = false;

void begin() {
  // These IDs remain exactly what the user's own config.local.h specifies.
  runtime.displayRegistryId = FW_REGISTRY_DEVICE_ID;
  runtime.displayIndoorId = FW_DISPLAY_INDOOR_ID;
  runtime.begin();
#if POULTRIQ_PEER_LAB
  peerMean.begin("ESP32_DEVICE_A");
#endif
  if (FW_SENSOR_PINS_CONFIRMED) {
    Wire.begin(FW_I2C_SDA, FW_I2C_SCL);
    Wire.setClock(100000);
    Wire.setClockStretchLimit(1500);
  }
  lastBatch = millis();
  Serial.println("Poultriq OUTDOOR: AHT20 + BH1750 + LCD; NO relay GPIO output.");
  Serial.printf("I2C SDA=GPIO%d SCL=GPIO%d, LCD enabled=%d, sensor wiring confirmed=%d\n",
                int(FW_I2C_SDA), int(FW_I2C_SCL), int(FW_LCD_ENABLED),
                int(FW_SENSOR_PINS_CONFIRMED));
  Serial.printf("MQTT network=%d, V2=%d, V2.1=%d (existing flags preserved)\n",
                int(FW_NETWORK_ENABLED), int(FW_V2_INTEGRATION), int(FW_V21_INTEGRATION));
}

void render(uint32_t now) {
  if (!FW_LCD_ENABLED || !FW_SENSOR_PINS_CONFIRMED)
    return;
  if (!lcdReady) {
    if (!poultry::elapsed(now, lcdRetry, 5000))
      return;
    lcdRetry = now;
    if (!bus.probe(FW_LCD_ADDRESS))
      return;
    lcd.begin(FW_LCD_COLUMNS, FW_LCD_ROWS, Wire);
    lcd.setBacklight(255);
    lcdReady = true;
    Serial.println("LCD I2C detected; displaying paired indoor/outdoor temperatures.");
  }
  if (!poultry::elapsed(now, lcdAt, 1000))
    return;
  lcdAt = now;
  if (!bus.probe(FW_LCD_ADDRESS)) {
    lcdReady = false;
    Serial.println("LCD unavailable; retrying I2C probe.");
    return;
  }

  double indoor = NAN, outside = NAN;
  const int64_t utc = runtime.nowSeconds();
  const bool clock = runtime.clockValid();
  bool remote = false;

#if FW_V2_INTEGRATION
  // The backend supplies a verified indoor mean for the OUTDOOR display.
  remote = clock && runtime.displayV2Received != 0 &&
           !poultry::elapsed(now, runtime.displayV2Received, 30000);
  if (remote) {
    indoor = runtime.displayV2.value(0, utc);
    outside = runtime.displayV2.value(1, utc);
  }
#elif FW_DRAFT_DISPLAY
  remote = clock && runtime.displayReceived != 0 &&
           runtime.display.valid(utc * 1000000) &&
           !poultry::elapsed(now, runtime.displayReceived, 30000);
  if (remote) {
    indoor = runtime.display.values[0];
    outside = runtime.display.values[1];
  }
#endif

#if POULTRIQ_PEER_LAB
  // If live V2 display is unavailable, use a strict 5/5 DHT22 V1 peer batch.
  if (!isfinite(indoor)) indoor=peerMean.freshValue();
#endif

  // Local outdoor AHT20 can be displayed with a fresh millis() reading even
  // before NTP connects; MQTT publication still requires a valid UTC clock.
  const bool localFresh = last.sampledAt != 0 &&
                          !poultry::elapsed(now, last.sampledAt, 30000);
  if (localFresh && isfinite(last.values[0]))
    outside = last.values[0];

  char lines[4][21] = {};
  // Contract V2.1: BOTH temperatures together on the 16-character first row.
  // Missing/stale indoor data => "IN:--"; NEVER substitute guessed sensor values.
  char pair[17] = {};
  poultry::v2::temperaturePair(pair, indoor, outside);
  snprintf(lines[0], sizeof(lines[0]), "%s", pair);
#if POULTRIQ_PEER_LAB
  // Request preview from local BH1750. L:-- means physical lamp state UNKNOWN.
  const double lux = localFresh ? last.values[2] : NAN;
  previewLight=poultriq_peer::lightPreview(lux,previewLight,isfinite(lux));
  snprintf(lines[1],sizeof(lines[1]),"L:-- REQ:%s",poultriq_peer::name(previewLight));
#else
  snprintf(lines[1], sizeof(lines[1]),
           "%s", isfinite(indoor) ? "Demo / relay OFF" : "Indoor: --");
#endif

  if (FW_LCD_ROWS == 4) {
    poultry::metricLine(lines[2], sizeof(lines[2]), "RH",
                        localFresh ? last.values[1] : NAN, "%");
    poultry::metricLine(lines[3], sizeof(lines[3]), "Lux",
                        localFresh ? last.values[2] : NAN, "lx");
  }
  for (unsigned row = 0; row < FW_LCD_ROWS; ++row) {
    char padded[21];
    memset(padded, ' ', FW_LCD_COLUMNS);
    padded[FW_LCD_COLUMNS] = 0;
    size_t n = strlen(lines[row]);
    if (n > FW_LCD_COLUMNS)
      n = FW_LCD_COLUMNS;
    memcpy(padded, lines[row], n);
    lcd.setCursor(0, row);
    lcd.print(padded);
  }
}

void tick() {
  uint32_t now = millis();
  if (!collecting)
    runtime.tick();
  now = millis();
#if POULTRIQ_PEER_LAB
  if (!collecting) peerMean.tick(runtime.connected(),runtime.clockValid(),runtime.nowSeconds());
#endif

  if (FW_SENSOR_PINS_CONFIRMED) {
    aht.tick(now);
    light.tick(now);
  }

  if (!collecting && poultry::elapsed(now, lastBatch, FW_SAMPLE_MS)) {
    lastBatch = now;
    batch.clear();
    batch.sampledAt = now;
    batch.seconds = runtime.clockValid() ? runtime.nowSeconds() : 0;
    collecting = true;
    ahtDone = lightDone = !FW_SENSOR_PINS_CONFIRMED;
    if (FW_SENSOR_PINS_CONFIRMED) {
      aht.request(now);
      light.request(now);
    }
  }

  if (collecting) {
    if (!ahtDone && aht.take()) {
      batch.values[0] = aht.temperature;
      batch.values[1] = aht.humidity;
      ahtDone = true;
    }
    if (!lightDone && light.take()) {
      batch.values[2] = light.lux; // BH1750 true lux; no LDR ADC conversion.
      lightDone = true;
    }
    if ((ahtDone && lightDone) || poultry::elapsed(now, batch.sampledAt, 400)) {
      collecting = false;
      last = batch;
      Serial.printf("[OUTDOOR SENSOR] T=%.1f C | RH=%.1f %% | Lux=%.1f\n",
                    batch.values[0], batch.values[1], batch.values[2]);
      // V1 telemetry is unchanged. Lampu ON/OFF is decided by Laravel, not
      // invented from outdoor lux and NEVER reported as physical lamp status.
      if (!runtime.submit(batch))
        Serial.println("MQTT V1 telemetry not queued (offline, clock invalid, or busy).");
    }
  } else {
    render(now);
  }

  if (poultry::elapsed(now, statusAt, 30000)) {
    statusAt = now;
    Serial.printf("[OUTDOOR STATUS] WiFi+MQTT=%s, UTC clock=%s; V2 display=%s\n",
                  runtime.connected() ? "ready" : "not ready",
                  runtime.clockValid() ? "ready" : "not ready",
                  (FW_V2_INTEGRATION && runtime.displayV2Received != 0) ? "received" : "inactive");
  }
}
} // namespace outdoor

void setup() { outdoor::begin(); }
void loop() {
  outdoor::tick();
  delay(1);
}
