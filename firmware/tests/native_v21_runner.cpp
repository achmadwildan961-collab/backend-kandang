#include <PoultriqV21.h>
#include <PoultriqSigned.h>
#include "../outdoor_nodemcu/config.example.h"
#include <iostream>
#include <string>
using namespace poultry;
void run(JsonDocument &in, JsonDocument &out) {
  const char *mode = in["mode"] | "validate", *device = in["device"] | "ESP32_DEVICE_A",
             *boot = in["boot"] | "00000000-0000-4000-8000-000000000011";
  uint32_t coop = in["coop"] | 1;
  int64_t now = in["now"] | int64_t(1796119200);
  const char *raw = in["raw"] | "";
  if (same(mode, "signed")) {
    char frame[4096], route[224], logical[224];
    const char *topic = in["topic"] | "", *key = in["key"] | "",
               *direction = in["direction"] | "up";
    bool ok = signedwire::frame(topic, raw, direction, key, frame, sizeof(frame)) &&
              signedwire::route(topic, route, sizeof(route)) &&
              signedwire::logical(route, logical, sizeof(logical));
    out["ok"] = ok;
    if (ok) {
      out["frame"] = frame;
      out["topic"] = route;
      out["logical"] = logical;
      const char *check = in["verify"] | frame;
      out["verified"] = signedwire::verify(topic, check, strlen(check), direction, key);
    }
    return;
  }
  if (same(mode, "mapping")) {
    auto p = out["pins"].to<JsonObject>();
    p["heater"] = v2::HeaterPin;
    p["light"] = v2::LightPin;
    p["cooling_fan"] = v2::CoolingPin;
    p["exhaust_fan"] = v2::ExhaustPin;
    out["sda"] = FW_I2C_SDA;
    out["scl"] = FW_I2C_SCL;
    out["physical"] = v2::DisabledRelays::enabled;
    out["ok"] = true;
    return;
  }
  if (same(mode, "session")) {
    v21::Session s;
    s.request(in["hello_id"], in["sequence"] | 1, now);
    auto results = out["results"].to<JsonArray>();
    for (JsonObjectConst step : in["steps"].as<JsonArrayConst>()) {
      if (step["disconnect"] | false)
        s.disconnect();
      int64_t t = step["now"] | now;
      const char *wire = step["raw"] | raw;
      auto r = results.add<JsonObject>();
      r["accepted"] = s.ready(wire, strlen(wire), coop, device, boot, t, step["retained"] | false,
                              step["trusted"] | true);
      r["valid"] = s.valid(t);
    }
    out["ok"] = true;
    return;
  }
  if (same(mode, "hello") || same(mode, "disabled-ack")) {
    char wire[1024];
    bool ok = false;
    const char *id = in["id"] | "00000000-0000-4000-8000-000000000099";
    if (same(mode, "hello"))
      ok = v21::hello(coop, device, boot, id, in["sequence"] | 1, now, wire, sizeof(wire));
    else {
      v2::Config c;
      v2::LightCommand command;
      const char *config = in["config"] | "";
      if (v2::parseConfig(config, strlen(config), coop, device, now, c) &&
          v2::parseLight(raw, strlen(raw), coop, device, boot, c, now, false, true, command))
        ok = v21::disabledAck(command, coop, device, boot, id, in["sequence"] | 3, now, wire,
                              sizeof(wire));
    }
    out["ok"] = ok;
    if (ok) {
      JsonDocument d;
      deserializeJson(d, wire);
      out["payload"].set(d);
    }
    return;
  }
  JsonDocument d;
  out["ok"] = v21::validate(raw, strlen(raw), coop, device, in["kind"] | "session_hello", now, d);
}
int main() {
  std::string line;
  while (std::getline(std::cin, line)) {
    JsonDocument in, out;
    if (deserializeJson(in, line))
      out["ok"] = false;
    else
      run(in, out);
    serializeJson(out, std::cout);
    std::cout << std::endl;
  }
}
