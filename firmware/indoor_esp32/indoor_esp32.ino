// Poultriq ESP32 indoor - V1 telemetry + V2/V2.1 software-staging compatible.
// Adapted from backend-kandang/dev firmware/indoor_esp32 (Phase E).
// Preserve installed user's config.local.h; physical relay outputs remain disabled.
#if !defined(POULTRIQ_EXAMPLE_ONLY) && __has_include("config.local.h")
#include "config.local.h"
#endif
#include "config.example.h"
#include <PoultriqArduino.h>
#include <DHT.h>
// Read-only lab peer bridge; existing sensor MQTT telemetry remains untouched.
#if FW_NETWORK_ENABLED && FW_DEVELOPMENT && !FW_MQTT_TLS
#define POULTRIQ_PEER_LAB 1
#include "PeerTelemetryMirror.h"
#else
#define POULTRIQ_PEER_LAB 0
#endif

#if !defined(ESP32)
#error "This sketch requires ESP32 Dev Module."
#endif

namespace indoor {
constexpr uint8_t pins[5] = FW_DHT_PINS;
static_assert(FW_MQ135_PIN == 32 || FW_MQ135_PIN == 33 || FW_MQ135_PIN == 34 ||
                  FW_MQ135_PIN == 35 || FW_MQ135_PIN == 36 || FW_MQ135_PIN == 39,
              "Classic ESP32 ADC1 required");
static_assert(FW_MQ135_WARMUP_MS <= 86400000UL, "Warm-up rollover bound");
DHT sensors[5] = {DHT(pins[0], DHT22), DHT(pins[1], DHT22), DHT(pins[2], DHT22),
                  DHT(pins[3], DHT22), DHT(pins[4], DHT22)};
poultry::Runtime runtime(poultry::Board::Indoor);
poultry::Batch batch, last;
poultry::v2::AdcAverage<5> gasFilter;
poultry::v2::DisabledRelays relays(FW_RELAY_ACTIVE_LOW);
#if POULTRIQ_PEER_LAB
poultriq_peer::Mirror peerLux(false); // exact Outdoor V1 telemetry subscription
poultriq_peer::Preview previewLight = poultriq_peer::Preview::Unknown;
uint32_t peerPreviewAt=0;
#endif
#if FW_V2_INTEGRATION
poultry::v2::Engine engine;
poultry::v2::Demand demand;
uint32_t diagnosticAt = 0;
#endif
uint32_t lastBatch = 0, started = 0, channelAt = 0;
uint8_t channel = 0;
bool collecting = false;

bool pinMapValid() {
  if (FW_MQ135_PIN == poultry::v2::ExhaustPin)
    return false;
  for (unsigned i = 0; i < 5; ++i) {
    // DHT pins cannot overlap SPI flash, GPIO input-only, MQ135 or any relay pin.
    if (pins[i] > 33 || pins[i] == 6 || pins[i] == 7 || pins[i] == 8 || pins[i] == 9 ||
        pins[i] == 10 || pins[i] == 11 || pins[i] == 25 || pins[i] == 26 || pins[i] == 27 ||
        pins[i] == 32 || pins[i] == FW_MQ135_PIN)
      return false;
    for (unsigned j = 0; j < i; ++j)
      if (pins[i] == pins[j])
        return false;
  }
  return true;
}

bool pinsEnabled = false, gasWarmed = false;

void begin() {
  runtime.begin();
#if POULTRIQ_PEER_LAB
  peerLux.begin("ESP32_DEVICE_B");
#endif
  relays.begin();  // Deliberately performs NO GPIO access.
  started = millis();
  lastBatch = started;
  pinsEnabled = FW_SENSOR_PINS_CONFIRMED && pinMapValid();
  if (pinsEnabled)
    for (auto &sensor : sensors)
      sensor.begin();
  if (pinsEnabled && FW_MQ135_ENABLED && FW_MQ135_WARMUP_MS > 0) {
    analogReadResolution(12);
    analogSetPinAttenuation(FW_MQ135_PIN, ADC_11db);
  }
  Serial.println("Indoor Poultriq: sensor + MQTT V1; GPIO heater/fans/light DISABLED.");
  Serial.printf("Sensor pins valid=%d, MQ135 configured=%d, V2=%d, V2.1=%d\n",
                int(pinsEnabled), int(FW_MQ135_ENABLED), int(FW_V2_INTEGRATION),
                int(FW_V21_INTEGRATION));
#if FW_SIMULATED_NH3_ENABLED
  Serial.print("DEMO ONLY simulated_nh3_ppm injection; not measured ppm: ");
  Serial.println(double(FW_SIMULATED_NH3_PPM));
#endif
}

void tick() {
  uint32_t now = millis();
  // Do not block individual DHT readings with synchronous MQTT socket waits.
  if (!collecting)
    runtime.tick();
  now = millis();
#if POULTRIQ_PEER_LAB
  if (!collecting) {
    peerLux.tick(runtime.connected(),runtime.clockValid(),runtime.nowSeconds());
    const double lux=peerLux.freshValue();
    previewLight=poultriq_peer::lightPreview(lux,previewLight,isfinite(lux));
    if (poultry::elapsed(now,peerPreviewAt,10000)) {
      peerPreviewAt=now;
      Serial.printf("[PEER LIGHT PREVIEW] BH1750 %.1f lux -> REQUEST %s; RELAY LOCKED, GPIO32 NOT DRIVEN\n",
                    lux,poultriq_peer::name(previewLight));
    }
  }
#endif

#if FW_V2_INTEGRATION
  const bool ready = runtime.connected() && runtime.configurationV2Healthy();
  const double simulated =
      FW_SIMULATED_NH3_ENABLED ? double(FW_SIMULATED_NH3_PPM) : NAN;
  demand = engine.evaluate(runtime.configurationV2(), last, runtime.nowSeconds(), ready,
                           simulated, last.seconds, FW_SIMULATED_NH3_ENABLED);
  // Light authority belongs to Laravel via BH1750 Outdoor + verified light command.
  demand.light = runtime.lightDemandV2();
  relays.apply(demand);  // DisabledRelays: demand never changes physical outputs.
  if (poultry::elapsed(now, diagnosticAt, 10000)) {
    diagnosticAt = now;
    Serial.printf("V2 DEMAND H=%d L=%d C=%d E=%d (-1=unknown); online=%d config_valid=%d; GPIO DISABLED\n",
                  int(demand.heater), int(demand.light), int(demand.cooling),
                  int(demand.exhaust), int(ready),
                  int(runtime.configurationV2().valid(runtime.nowSeconds())));
  }
#endif

  if (!collecting && poultry::elapsed(now, lastBatch, FW_SAMPLE_MS)) {
    lastBatch = now;
    batch.clear();
    batch.sampledAt = now;
    batch.seconds = runtime.clockValid() ? runtime.nowSeconds() : 0;
    collecting = true;
    channel = 0;
    channelAt = now;
  }
  if (!collecting)
    return;
  if (poultry::elapsed(now, batch.sampledAt, 1000)) {
    collecting = false;
    last.clear();  // No reuse of earlier five-sensor batch after a timeout.
    Serial.println("DHT22 batch exceeded 1000ms; discarded.");
    return;
  }
  if (channel < 5) {
    if (!poultry::elapsed(now, channelAt, 10))
      return;
    channelAt = now;
    if (pinsEnabled) {
      const double t = sensors[channel].readTemperature();
      const double h = sensors[channel].readHumidity();
      batch.values[channel] = poultry::inRange(t, -40, 80) ? t : NAN;
      batch.values[channel + 5] = poultry::inRange(h, 0, 100) ? h : NAN;
      // Preserve the original per-sensor Serial Monitor logging from user's ZIP.
      Serial.printf("Sensor %c | Suhu: %.1f C | Kelembapan: %.1f %%\n",
                    'A' + channel, t, h);
    }
    ++channel;
    return;
  }

  if (FW_MQ135_WARMUP_MS > 0 && poultry::elapsed(now, started, FW_MQ135_WARMUP_MS))
    gasWarmed = true;
  const bool gasReady = pinsEnabled && FW_MQ135_ENABLED && gasWarmed;
  const double rawGas = gasReady ? double(analogRead(FW_MQ135_PIN)) : NAN;
  batch.values[10] = gasFilter.sample(rawGas, now, FW_SAMPLE_MS * 2, gasReady);
  if (gasReady)
    Serial.printf("MQ135 | raw ADC: %.0f | filtered ADC: %.1f (BUKAN NH3 ppm)\n",
                  rawGas, batch.values[10]);
  else if (pinsEnabled && FW_MQ135_ENABLED)
    Serial.println("MQ135 | warm-up / unavailable; no reading published");

  collecting = false;
  last = batch;
  // Existing V1 MQTT format unchanged, compatible with Laravel legacy ingestor.
  if (!runtime.submit(batch))
    Serial.println("MQTT telemetry not queued (offline, invalid clock or busy queue)");
#if FW_DRAFT_INTEGRATION
  const auto &config = runtime.operational();
  const bool fresh = runtime.clockValid() &&
                     !poultry::elapsed(now, batch.sampledAt, 300000);
  auto gas = poultry::gasDemand(batch.values[10], config.gas, fresh, false,
                                config.valid(runtime.nowSeconds() * 1000000));
  auto legacyDemand = poultry::integratedThermal(
      poultry::indoorAverage(batch, fresh), config.low, config.high, gas,
      fresh, config.valid(runtime.nowSeconds() * 1000000));
  (void)legacyDemand;  // No GPIO or fake reported state.
#endif
}
}  // namespace indoor

void setup() { indoor::begin(); }
void loop() {
  indoor::tick();
  delay(1);
}
