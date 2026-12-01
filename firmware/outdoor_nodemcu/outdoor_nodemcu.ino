#if !defined(POULTRIQ_EXAMPLE_ONLY) && __has_include("config.local.h")
#include "config.local.h"
#endif
#include "config.example.h"
#include <PoultriqArduino.h>
#include <LiquidCrystal_PCF8574.h>
#if !defined(ESP8266)
#error "This sketch requires NodeMCU ESP8266."
#endif

namespace outdoor {
static_assert((FW_LCD_COLUMNS == 16 && FW_LCD_ROWS == 2) ||
                  (FW_LCD_COLUMNS == 20 && FW_LCD_ROWS == 4),
              "Supported LCD geometry 16x2 or20x4");
static_assert(FW_AHT20_ADDRESS == 0x38, "AHT20 address is0x38");
static_assert(FW_BH1750_ADDRESS == 0x23 || FW_BH1750_ADDRESS == 0x5c,
              "BH1750 address follows ADDR pin");
static_assert(FW_I2C_SDA != FW_I2C_SCL, "Distinct I2C pins required");
poultry::Runtime runtime(poultry::Board::Outdoor);
poultry::WireBus bus;
poultry::Aht20<poultry::WireBus> aht(bus, FW_AHT20_ADDRESS);
poultry::Bh1750<poultry::WireBus> light(bus, FW_BH1750_ADDRESS);
LiquidCrystal_PCF8574 lcd(FW_LCD_ADDRESS);
poultry::Batch batch, last;
uint32_t lastBatch = 0, lcdAt = 0, lcdRetry = 0;
bool collecting = false, ahtDone = false, lightDone = false, lcdReady = false;
void begin() {
  runtime.displayRegistryId = FW_REGISTRY_DEVICE_ID;
  runtime.displayIndoorId = FW_DISPLAY_INDOOR_ID;
  runtime.begin();
  if (FW_SENSOR_PINS_CONFIRMED) {
    Wire.begin(FW_I2C_SDA, FW_I2C_SCL);
    Wire.setClock(100000);
    Wire.setClockStretchLimit(1500);
  }
  lastBatch = millis();
  Serial.println("Outdoor: AHT20 + BH1750 only. Missing lux omitted; no LDR conversion.");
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
  }
  if (!poultry::elapsed(now, lcdAt, 1000))
    return;
  lcdAt = now;
  if (!bus.probe(FW_LCD_ADDRESS)) {
    lcdReady = false;
    return;
  }
  char lines[4][21] = {};
  const int64_t utc = runtime.nowSeconds();
  bool clock = runtime.clockValid();
  double indoor = NAN, outside = NAN;
  bool remote = false;
#if FW_V2_INTEGRATION
  remote = clock && !poultry::elapsed(now, runtime.displayV2Received, 30000);
  if (remote) {
    indoor = runtime.displayV2.value(0, utc);
    outside = runtime.displayV2.value(1, utc);
  }
#elif FW_DRAFT_DISPLAY
  remote = clock && runtime.display.valid(utc * 1000000) &&
           !poultry::elapsed(now, runtime.displayReceived, 30000);
  if (remote) {
    indoor = runtime.display.values[0];
    outside = runtime.display.values[1];
  }
#endif
  bool localFresh = clock && poultry::v2::fresh(last.seconds, utc, 30) &&
                    !poultry::elapsed(now, last.sampledAt, 30000);
  if (localFresh)
    outside = last.values[0];
  char pair[17];
  poultry::v2::temperaturePair(pair, indoor, outside);
  snprintf(lines[0], 21, "%s", pair);
  snprintf(lines[1], 21, "%s", isfinite(indoor) ? "Demo / relay OFF" : "Indoor: --");
  if (FW_LCD_ROWS == 4) {
    poultry::metricLine(lines[2], 21, "RH", localFresh ? last.values[1] : NAN, "%");
    poultry::metricLine(lines[3], 21, "Lux", localFresh ? last.values[2] : NAN, "lx");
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
      batch.values[2] = light.lux;
      lightDone = true;
    }
    if ((ahtDone && lightDone) || poultry::elapsed(now, batch.sampledAt, 400)) {
      collecting = false;
      last = batch;
      runtime.submit(batch);
    }
  } else
    render(now);
}
} // namespace outdoor
void setup() {
  outdoor::begin();
}
void loop() {
  outdoor::tick();
  delay(1);
}
