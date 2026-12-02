#pragma once
#include "PoultriqConfig.h"

namespace poultry {
namespace v2 {
constexpr const char *ContractName = "phase8_4_demo_v2";
// PCB report V2.1; physical wiring/polarity remain unverified and driver stays disabled.
constexpr uint8_t HeaterPin = 25, LightPin = 32, CoolingPin = 26, ExhaustPin = 27;
constexpr const char *Names[] = {"heater", "light", "cooling_fan", "exhaust_fan"};
inline int64_t seconds(const char *value) {
  int64_t us = value && strlen(value) == 20 ? parseUtc(value) : -1;
  return us > 0 ? us / 1000000 : -1;
}
inline bool positive(JsonVariantConst v) {
  return !v.is<bool>() && v.is<uint32_t>() && v.as<uint32_t>() > 0 && v.as<uint32_t>() <= INT32_MAX;
}
inline bool identity(JsonObjectConst o, uint32_t coop, const char *device, const char *kind) {
  return positive(o["schema_version"]) && o["schema_version"].as<unsigned>() == 2 &&
         same(o["contract"], ContractName) && positive(o["coop_id"]) && coop &&
         o["coop_id"].as<uint32_t>() == coop && identifier(device) &&
         same(o["device_identifier"], device) && same(o["kind"], kind);
}
inline bool topic(char *out, size_t cap, uint32_t coop, const char *device, const char *suffix) {
  bool allowed = false;
  for (auto s : {"config/threshold", "actuator/set", "actuator/status", "ack", "display"})
    allowed |= same(suffix, s);
  if (!allowed || !coop || coop > INT32_MAX || !identifier(device))
    return false;
  int n = snprintf(out, cap, "smart-kandang/coops/%lu/devices/%s/integration/v2/%s",
                   (unsigned long)coop, device, suffix);
  return n > 0 && size_t(n) < cap;
}
struct Config {
  uint32_t version = 0, freshness = 0;
  double heaterOn = NAN, heaterOff = NAN, coolingOn = NAN, coolingOff = NAN;
  double gasOn = NAN, gasOff = NAN, gasCritical = NAN, minLux = NAN, maxLux = NAN;
  bool automatic = false;
  int64_t generated = -1, expires = -1;
  char message[37] = {}, hash[65] = {};
  bool valid(int64_t now) const {
    return version && generated > 0 && generated <= now && now < expires;
  }
};
inline bool parseConfig(const char *raw, size_t len, uint32_t coop, const char *device, int64_t now,
                        Config &result, bool recovery = false) {
  if (!raw || !len || len >= 2048)
    return false;
  JsonDocument d;
  if (deserializeJson(d, raw, len, DeserializationOption::NestingLimit(3)))
    return false;
  JsonObjectConst o = d.as<JsonObjectConst>();
  const char *const keys[] = {"schema_version", "contract",   "coop_id",        "device_identifier",
                              "kind",           "message_id", "config_version", "settings",
                              "generated_at",   "expires_at", "payload_hash"};
  if (!exactKeys(o, keys) || !identity(o, coop, device, "configuration") ||
      !positive(o["config_version"]) || !uuidString(o["message_id"]) || !hex64(o["payload_hash"]))
    return false;
  Config c;
  c.generated = seconds(o["generated_at"]);
  c.expires = seconds(o["expires_at"]);
  c.version = o["config_version"];
  if (c.generated < 1 || c.expires <= c.generated || c.expires - c.generated > 3600 ||
      (!recovery && !c.valid(now)))
    return false;
  JsonObjectConst s = o["settings"].as<JsonObjectConst>();
  const char *const fields[] = {"profile",
                                "temperature_unit",
                                "heater_on",
                                "heater_off",
                                "cooling_on",
                                "cooling_off",
                                "gas_source",
                                "gas_unit",
                                "max_gas_simulated",
                                "exhaust_off_simulated",
                                "critical_gas_simulated",
                                "min_lux",
                                "max_lux",
                                "lighting_mode",
                                "light_unit",
                                "freshness_seconds",
                                "physical_outputs_enabled"};
  if (!exactKeys(s, fields) || !same(s["profile"], "broiler_100g_demo_no_animals") ||
      !same(s["temperature_unit"], "celsius") || !same(s["gas_source"], "simulated_nh3_ppm") ||
      !same(s["gas_unit"], "ppm") || !same(s["light_unit"], "lux") ||
      (!same(s["lighting_mode"], "auto") && !same(s["lighting_mode"], "manual")) ||
      !s["physical_outputs_enabled"].is<bool>() || s["physical_outputs_enabled"].as<bool>() ||
      !positive(s["freshness_seconds"]) || s["freshness_seconds"].as<unsigned>() > 300)
    return false;
  for (auto k : {"heater_on", "heater_off", "cooling_on", "cooling_off"})
    if (!number(s[k], -40, 80))
      return false;
  for (auto k : {"max_gas_simulated", "exhaust_off_simulated", "critical_gas_simulated"})
    if (!number(s[k], 0, 1000))
      return false;
  if (!number(s["min_lux"], 0, 65535) || !number(s["max_lux"], 0, 65535))
    return false;
  c.heaterOn = s["heater_on"];
  c.heaterOff = s["heater_off"];
  c.coolingOn = s["cooling_on"];
  c.coolingOff = s["cooling_off"];
  c.gasOn = s["max_gas_simulated"];
  c.gasOff = s["exhaust_off_simulated"];
  c.gasCritical = s["critical_gas_simulated"];
  c.minLux = s["min_lux"];
  c.maxLux = s["max_lux"];
  c.freshness = s["freshness_seconds"];
  c.automatic = same(s["lighting_mode"], "auto");
  if (!(c.heaterOn < c.heaterOff && c.heaterOff <= c.coolingOff && c.coolingOff < c.coolingOn &&
        c.gasOff < c.gasOn && c.gasOn < c.gasCritical && c.minLux < c.maxLux))
    return false;
  char computed[65];
  ConfigCanonical canonical(raw, len);
  if (!canonical.hash(computed) || !same(computed, o["payload_hash"]))
    return false;
  strcpy(c.hash, o["payload_hash"]);
  strcpy(c.message, o["message_id"]);
  result = c;
  return true;
}
// Atomic single-blob storage contract. Read-back verification is mandatory before applied.
template <class Storage> class Store {
  Storage &storage_;
  uint32_t coop_;
  const char *device_;
  bool healthy_ = false;
  char scratch_[2048] = {};

public:
  Config current;
  Store(Storage &storage, uint32_t coop, const char *device)
      : storage_(storage), coop_(coop), device_(device) {}
  bool healthy() const {
    return healthy_;
  }
  bool recover() {
    size_t n = 0;
    current = Config{};
    if (!storage_.read(scratch_, sizeof(scratch_), n))
      return healthy_ = false;
    return healthy_ = !n || parseConfig(scratch_, n, coop_, device_, 0, current, true);
  }
  bool accept(const char *raw, size_t n, int64_t now) {
    Config next;
    if (!healthy_ || !parseConfig(raw, n, coop_, device_, now, next))
      return false;
    if (next.version < current.version)
      return false;
    if (next.version == current.version)
      return same(next.hash, current.hash);
    if (same(next.message, current.message))
      return false;
    if (!storage_.write(raw, n)) {
      healthy_ = false;
      return false;
    }
    size_t read = 0;
    if (!storage_.read(scratch_, sizeof(scratch_), read) || read != n ||
        memcmp(scratch_, raw, n) != 0 || !parseConfig(scratch_, read, coop_, device_, now, next)) {
      healthy_ = false;
      return false;
    }
    current = next;
    return true;
  }
};
struct Demand {
  Truth heater = Truth::Unknown, light = Truth::Unknown, cooling = Truth::Unknown,
        exhaust = Truth::Unknown;
};
inline bool fresh(int64_t stamp, int64_t now, uint32_t ttl) {
  return stamp > 0 && stamp <= now && now - stamp < ttl;
}
class Engine {
  Demand previous_;
  int64_t evaluated_ = 0, temperatureAt_ = 0, gasAt_ = 0, lightAt_ = 0;
  char hash_[65] = {};

public:
  // Batch is locally acquired: five positions are fixed DHT IDs, one coherent timestamp.
  Demand evaluate(const Config &c, const Batch &batch, int64_t now, bool online,
                  double simulatedPpm = NAN, int64_t gasTime = 0, bool simulated = false,
                  double lux = NAN, int64_t luxTime = 0) {
    Demand result;
    if (!online || !c.valid(now)) {
      previous_ = result;
      evaluated_ = 0;
      return result;
    }
    Demand old;
    if (same(hash_, c.hash) && fresh(evaluated_, now, c.freshness))
      old = previous_;
    double avg = indoorAverage(batch, fresh(batch.seconds, now, c.freshness) &&
                                          batch.seconds >= temperatureAt_);
    if (isfinite(avg)) {
      temperatureAt_ = batch.seconds;
      result.heater =
          avg <= c.heaterOn ? Truth::On : (avg >= c.heaterOff ? Truth::Off : old.heater);
      result.cooling =
          avg >= c.coolingOn ? Truth::On : (avg <= c.coolingOff ? Truth::Off : old.cooling);
      if (result.heater == Truth::On && result.cooling == Truth::On)
        result.heater = result.cooling = Truth::Unknown;
    }
    if (simulated && inRange(simulatedPpm, 0, 1000) && fresh(gasTime, now, c.freshness) &&
        gasTime >= gasAt_) {
      gasAt_ = gasTime;
      result.exhaust = simulatedPpm >= c.gasOn
                           ? Truth::On
                           : (simulatedPpm <= c.gasOff ? Truth::Off : old.exhaust);
    }
    if (c.automatic && inRange(lux, 0, 65535) && fresh(luxTime, now, c.freshness) &&
        luxTime >= lightAt_) {
      lightAt_ = luxTime;
      result.light = lux < c.minLux ? Truth::On : (lux > c.maxLux ? Truth::Off : old.light);
    }
    previous_ = result;
    evaluated_ = now;
    strcpy(hash_, c.hash);
    return result;
  }
};
struct LightCommand {
  char request[37] = {}, boot[37] = {}, digest[65] = {};
  uint32_t version = 0;
  bool automatic = false, on = false;
  int64_t generated = -1, expires = -1;
};
inline bool parseLight(const char *raw, size_t len, uint32_t coop, const char *device,
                       const char *boot, const Config &c, int64_t now, bool retained, bool trusted,
                       LightCommand &out) {
  if (!trusted || retained || !c.valid(now) || !raw || !len || len >= 1024)
    return false;
  JsonDocument d;
  if (deserializeJson(d, raw, len, DeserializationOption::NestingLimit(2)))
    return false;
  auto o = d.as<JsonObjectConst>();
  const char *const keys[] = {"schema_version", "contract",   "coop_id",       "device_identifier",
                              "kind",           "request_id", "boot_id",       "config_version",
                              "actuator",       "mode",       "desired_state", "retained",
                              "generated_at",   "expires_at"};
  if (!exactKeys(o, keys) || !identity(o, coop, device, "command") ||
      !uuidString(o["request_id"]) || !uuidString(o["boot_id"]) || !same(o["boot_id"], boot) ||
      !positive(o["config_version"]) || o["config_version"].as<uint32_t>() != c.version ||
      !same(o["actuator"], "light") || !same(o["mode"], c.automatic ? "auto" : "manual") ||
      !o["desired_state"].is<bool>() || !o["retained"].is<bool>() || o["retained"].as<bool>())
    return false;
  LightCommand next;
  next.generated = seconds(o["generated_at"]);
  next.expires = seconds(o["expires_at"]);
  if (next.generated < 1 || next.generated > now || next.expires <= now ||
      next.expires - next.generated > 30)
    return false;
  next.version = c.version;
  next.automatic = c.automatic;
  next.on = o["desired_state"];
  strcpy(next.request, o["request_id"]);
  strcpy(next.boot, boot);
  ConfigCanonical canonical(raw, len);
  if (!canonical.hash(next.digest))
    return false;
  out = next;
  return true;
}
class LightInbox {
  LightCommand current_;
  bool active_ = false;

public:
  bool accept(const LightCommand &next) {
    if (same(next.request, current_.request))
      return same(next.digest, current_.digest);
    // Whole-second wire lacks sequence: require strictly newer issuance. Backend must serialize.
    if (next.generated <= current_.generated)
      return false;
    current_ = next;
    active_ = true;
    return true;
  }
  void invalidate() {
    active_ = false;
  } // Keep replay watermark until new boot.
  Truth demand(const Config &c, const char *boot, int64_t now, bool online) {
    if (!online || !c.valid(now) || current_.version != c.version ||
        current_.automatic != c.automatic || !same(current_.boot, boot) ||
        now < current_.generated || now >= current_.expires)
      active_ = false;
    return active_ ? (current_.on ? Truth::On : Truth::Off) : Truth::Unknown;
  }
};
// Deliberately no GPIO API calls in Phase B. Polarity describes future wiring, not permission.
class DisabledRelays {
public:
  explicit DisabledRelays(bool activeLow = true) : activeLow_(activeLow) {}
  bool activeLevel(bool on) const {
    return activeLow_ ? !on : on;
  }
  void begin() {}
  void apply(const Demand &) {}
  Demand reported() const {
    return Demand{};
  }
  static constexpr bool enabled = false;

private:
  bool activeLow_;
};
template <size_t N = 5> class AdcAverage {
  double samples_[N] = {};
  size_t count_ = 0, index_ = 0;
  uint32_t last_ = 0;

public:
  double sample(double adc, uint32_t now, uint32_t maximumGap, bool ready) {
    if (!ready || !inRange(adc, 0, 4095)) {
      count_ = index_ = 0;
      return NAN;
    }
    if (count_ && elapsed(now, last_, maximumGap))
      count_ = index_ = 0;
    last_ = now;
    samples_[index_] = adc;
    index_ = (index_ + 1) % N;
    if (count_ < N)
      ++count_;
    double sum = 0;
    for (size_t i = 0; i < count_; ++i)
      sum += samples_[i];
    return sum / count_;
  }
};
inline bool feedback(JsonDocument &d, const Config &c, const char *kind, uint32_t coop,
                     const char *device, const char *boot, const char *id, uint32_t sequence,
                     int64_t now) {
  if (!c.version || !feedbackBase(d, kind, coop, device, boot, id, sequence, now))
    return false;
  d["schema_version"] = 2;
  d["contract"] = ContractName;
  d["config_version"] = c.version;
  return true;
}
inline bool ack(const Config &c, const char *status, uint32_t coop, const char *device,
                const char *boot, const char *id, uint32_t sequence, int64_t now, char *out,
                size_t cap) {
  JsonDocument d;
  if (!c.valid(now) ||
      (!same(status, "acknowledged") && !same(status, "applied") && !same(status, "rejected")) ||
      !feedback(d, c, "ack", coop, device, boot, id, sequence, now))
    return false;
  d["configuration_message_id"] = c.message;
  d["payload_hash"] = c.hash;
  d["status"] = status;
  return serialize(d, out, cap);
}
inline bool report(const Config &c, uint32_t coop, const char *device, const char *boot,
                   const char *id, uint32_t sequence, int64_t now, char *out, size_t cap) {
  JsonDocument d;
  if (!feedback(d, c, "report", coop, device, boot, id, sequence, now))
    return false;
  d["feedback_kind"] = "gpio";
  auto states = d["states"].to<JsonObject>();
  for (auto name : Names)
    states[name] = nullptr; // Demands must NEVER become GPIO feedback.
  return serialize(d, out, cap);
}
struct Display {
  double temperatures[2] = {NAN, NAN};
  int64_t recorded[2] = {0, 0}, generated = -1, expires = -1;
  double value(unsigned i, int64_t now) const {
    return i < 2 && generated <= now && now < expires && fresh(recorded[i], now, 30)
               ? temperatures[i]
               : NAN;
  }
};
inline bool parseDisplay(const char *raw, size_t len, uint32_t coop, const char *device,
                         int64_t now, bool retained, Display &out) {
  if (retained || !raw || !len || len >= 2048)
    return false;
  JsonDocument d;
  if (deserializeJson(d, raw, len, DeserializationOption::NestingLimit(4)))
    return false;
  char digest[65];
  ConfigCanonical canonical(raw, len);
  if (!canonical.hash(digest))
    return false; // Reject duplicate keys/trailing data too.
  auto o = d.as<JsonObjectConst>();
  const char *const keys[] = {"schema_version", "contract",     "coop_id",    "device_identifier",
                              "kind",           "generated_at", "expires_at", "temperatures"};
  if (!exactKeys(o, keys) || !identity(o, coop, device, "display"))
    return false;
  Display next;
  next.generated = seconds(o["generated_at"]);
  next.expires = seconds(o["expires_at"]);
  if (next.generated < 1 || next.generated > now || next.expires <= now ||
      next.expires - next.generated > 30)
    return false;
  const char *const metrics[] = {"indoor", "outdoor"};
  auto values = o["temperatures"].as<JsonObjectConst>();
  if (!exactKeys(values, metrics))
    return false;
  for (unsigned i = 0; i < 2; ++i) {
    auto m = values[metrics[i]].as<JsonObjectConst>();
    const char *const fields[] = {"value", "unit", "status", "recorded_at"};
    if (!exactKeys(m, fields) || !same(m["unit"], "celsius") || !number(m["value"], -40, 80, true))
      return false;
    int64_t recorded = m["recorded_at"].isNull() ? 0 : seconds(m["recorded_at"]);
    if (!m["recorded_at"].isNull() && (recorded < 1 || recorded > next.generated))
      return false;
    if (same(m["status"], "fresh")) {
      if (m["value"].isNull() || !fresh(recorded, next.generated, 30))
        return false;
      next.temperatures[i] = m["value"];
      next.recorded[i] = recorded;
    } else if (!m["value"].isNull() ||
               (!same(m["status"], "missing") && !same(m["status"], "stale") &&
                !same(m["status"], "invalid")))
      return false;
  }
  out = next;
  return true;
}
inline void temperaturePair(char out[17], double indoor, double outdoor) {
  char a[8], b[8];
  if (inRange(indoor, -40, 80))
    snprintf(a, sizeof(a), "%.1f", indoor);
  else
    strcpy(a, "--");
  if (inRange(outdoor, -40, 80))
    snprintf(b, sizeof(b), "%.1f", outdoor);
  else
    strcpy(b, "--");
  // Worst-case -40.0/-40.0 needs 17 columns; shorten both to integer only then.
  if (strlen(a) + strlen(b) > 9) {
    snprintf(a, sizeof(a), "%.0f", indoor);
    snprintf(b, sizeof(b), "%.0f", outdoor);
  }
  snprintf(out, 17, "IN:%s OUT:%s", a, b);
}
} // namespace v2
} // namespace poultry
