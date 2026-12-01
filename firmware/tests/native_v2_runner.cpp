// Host harness for the identical header compiled into both sketches; no hardware/network.
#include <PoultriqV2.h>
#include <iostream>
#include <string>
using namespace poultry;
struct Storage {
  std::string data;
  bool fail = false, corrupt = false, readFail = false;
  unsigned writes = 0;
  bool read(char *out, size_t cap, size_t &n) {
    n = data.size();
    if (readFail || n >= cap)
      return false;
    memcpy(out, data.data(), n);
    out[n] = 0;
    return true;
  }
  bool write(const char *raw, size_t n) {
    ++writes;
    if (fail)
      return false;
    data.assign(raw, n);
    if (corrupt)
      data[0] = '!';
    return true;
  }
};
double numeric(JsonVariantConst v) {
  return !v.is<bool>() && v.is<double>() ? v.as<double>() : NAN;
}
void demands(JsonObject o, const v2::Demand &d) {
  Truth values[] = {d.heater, d.light, d.cooling, d.exhaust};
  for (unsigned i = 0; i < 4; ++i) {
    if (values[i] == Truth::Unknown)
      o[v2::Names[i]] = nullptr;
    else
      o[v2::Names[i]] = values[i] == Truth::On;
  }
}
void execute(JsonDocument &in, JsonDocument &out) {
  const char *mode = in["mode"] | "";
  const char *device = in["device"] | "ESP32_DEVICE_A";
  uint32_t coop = in["coop"] | 1;
  int64_t now = in["now"] | int64_t(1796112000);
  const char *boot = "00000000-0000-4000-8000-000000000002";
  const char *id = "00000000-0000-4000-8000-000000000003";
  const char *raw = in["config"] | "";
  v2::Config c;
  bool parsed = v2::parseConfig(raw, strlen(raw), coop, device, now, c);
  char buffer[2048] = {};
  bool ok = false;
  if (same(mode, "config")) {
    Storage s;
    s.data = in["stored"] | "";
    s.readFail = in["read_fail"] | false;
    v2::Store<Storage> store(s, coop, device);
    out["recovered"] = store.recover();
    auto results = out["results"].to<JsonArray>();
    for (JsonObjectConst step : in["steps"].as<JsonArrayConst>()) {
      if (step["reboot"] | false)
        store.recover();
      s.fail = step["fail"] | false;
      s.corrupt = step["corrupt"] | false;
      const char *wire = step["raw"] | "";
      auto r = results.add<JsonObject>();
      r["accepted"] = store.accept(wire, strlen(wire), step["now"] | now);
      r["version"] = store.current.version;
      r["healthy"] = store.healthy();
      r["valid"] = store.current.valid(step["now"] | now);
      r["writes"] = s.writes;
    }
    out["writes"] = s.writes;
    out["stored"] = s.data;
    ok = true;
  } else if (same(mode, "parse"))
    ok = parsed;
  else if (same(mode, "control") && parsed) {
    v2::Engine engine;
    auto results = out["results"].to<JsonArray>();
    for (JsonObjectConst step : in["steps"].as<JsonArrayConst>()) {
      if (step["reboot"] | false)
        engine = v2::Engine{};
      if (step["config"].is<const char *>()) {
        const char *next = step["config"];
        v2::Config nc;
        if (v2::parseConfig(next, strlen(next), coop, device, step["now"] | now, nc))
          c = nc;
      }
      Batch batch;
      batch.seconds = step["recorded_at"] | now;
      unsigned i = 0;
      for (JsonVariantConst v : step["temperatures"].as<JsonArrayConst>())
        if (i < 5)
          batch.values[i++] = numeric(v);
      // Host-only malformed cardinality cannot masquerade as the fixed five-sensor local batch.
      if (step["temperatures"].as<JsonArrayConst>().size() != 5)
        batch.values[0] = NAN;
      auto r = results.add<JsonObject>();
      auto d =
          engine.evaluate(c, batch, step["now"] | now, step["online"] | true, numeric(step["gas"]),
                          step["gas_at"] | now, step["simulated"] | false, numeric(step["lux"]),
                          step["lux_at"] | now);
      demands(r["demand"].to<JsonObject>(), d);
      v2::DisabledRelays driver(step["active_low"] | true);
      driver.begin();
      driver.apply(d);
      demands(r["reported"].to<JsonObject>(), driver.reported());
      r["enabled"] = driver.enabled;
    }
    ok = true;
  } else if (same(mode, "command") && parsed) {
    v2::LightInbox inbox;
    auto results = out["results"].to<JsonArray>();
    for (JsonObjectConst step : in["steps"].as<JsonArrayConst>()) {
      const char *wire = step["raw"] | "";
      int64_t t = step["now"] | now;
      if (step["disconnect"] | false)
        inbox.invalidate();
      v2::LightCommand command;
      bool valid = v2::parseLight(wire, strlen(wire), coop, device, step["boot"] | boot, c, t,
                                  step["retained"] | false, step["trusted"] | false, command);
      auto r = results.add<JsonObject>();
      r["accepted"] = valid && inbox.accept(command);
      Truth demand = inbox.demand(c, step["boot"] | boot, t, step["online"] | true);
      if (demand == Truth::Unknown)
        r["demand"] = nullptr;
      else
        r["demand"] = demand == Truth::On;
    }
    ok = true;
  } else if ((same(mode, "ack") || same(mode, "report")) && parsed) {
    ok = same(mode, "ack") ? v2::ack(c, in["status"] | "applied", coop, device, boot, id,
                                     in["sequence"] | 1, now, buffer, sizeof(buffer))
                           : v2::report(c, coop, device, boot, id, in["sequence"] | 1, now, buffer,
                                        sizeof(buffer));
    if (ok) {
      JsonDocument p;
      deserializeJson(p, buffer);
      out["payload"].set(p);
      out["wire"] = buffer;
    }
  } else if (same(mode, "display")) {
    const char *wire = in["raw"] | "";
    v2::Display d;
    ok = v2::parseDisplay(wire, strlen(wire), coop, in["device"] | "ESP32_DEVICE_B", now,
                          in["retained"] | false, d);
    if (ok) {
      double indoor = d.value(0, in["render_at"] | now),
             outdoor = d.value(1, in["render_at"] | now);
      char line[17];
      v2::temperaturePair(line, indoor, outdoor);
      out["line"] = line;
      if (isfinite(indoor))
        out["indoor"] = indoor;
      else
        out["indoor"] = nullptr;
    }
  } else if (same(mode, "adc")) {
    v2::AdcAverage<5> filter;
    auto a = out["values"].to<JsonArray>();
    for (JsonObjectConst step : in["steps"].as<JsonArrayConst>()) {
      double v = filter.sample(numeric(step["value"]), step["at"] | 0, 20000, step["ready"] | true);
      if (isfinite(v))
        a.add(v);
      else
        a.add(nullptr);
    }
    ok = true;
  } else if (same(mode, "topic")) {
    ok = v2::topic(buffer, sizeof(buffer), coop, device, in["suffix"] | "");
    out["topic"] = buffer;
  }
  out["ok"] = ok;
}
int main() {
  std::string line;
  while (std::getline(std::cin, line)) {
    JsonDocument in, out;
    if (deserializeJson(in, line))
      out["ok"] = false;
    else
      execute(in, out);
    serializeJson(out, std::cout);
    std::cout << std::endl;
  }
  return 0;
}
