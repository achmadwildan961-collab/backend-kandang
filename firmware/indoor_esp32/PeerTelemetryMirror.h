#pragma once
// LAB-ONLY READ-ONLY V1 peer telemetry mirror. NOT authenticated V2.1 transport.
// Two MQTT connections per board: existing Runtime telemetry + this subscriber.
// The subscriber NEVER publishes MQTT commands or touches any GPIO.
// Uses existing config.local.h values (FW_MQTT_HOST, port, credentials, coop).
#include <ArduinoJson.h>
#include <MQTT.h>
#include <WiFiClient.h>
#include <math.h>
#include <stdint.h>
#include <string.h>
#include <stdio.h>
#include "PeerPreview.h"

namespace poultriq_peer {
class Mirror {
  WiFiClient socket_;
  MQTTClient mqtt_{1280, 128};
  bool indoorSource_;
  char topic_[160] = {};
  uint32_t lastAttempt_ = 0;
  bool firstAttempt_ = true;
  bool subscribed_ = false;
  int64_t lastSampleTime_ = 0;
  int64_t utcNow_ = 0;
  bool clockOk_ = false;
  double value_ = NAN;
  uint32_t receivedAt_ = 0;
  bool available_ = false;
  const char *const indoorIds_[5] = {
    "indoor_dht22_1", "indoor_dht22_2", "indoor_dht22_3",
    "indoor_dht22_4", "indoor_dht22_5"
  };

  void receive(char* topic, char* bytes, int len) {
    if (!clockOk_ || !subscribed_ || !topic || strcmp(topic, topic_) ||
        !bytes || len < 1 || len > 1100) return;
    JsonDocument d;
    if (deserializeJson(d, bytes, (size_t)len,
                        DeserializationOption::NestingLimit(4))) return;
    JsonObjectConst o = d.as<JsonObjectConst>();
    if (o.isNull() || o.size() != 3 ||
        !o["message_id"].is<const char*>() ||
        !o["sent_at"].is<const char*>() ||
        !o["readings"].is<JsonArrayConst>()) return;
    const char* stamp = o["sent_at"].as<const char*>();
    // Shared V1 clock parser accepts strictly formatted UTC timestamps.
    int64_t t = poultry::v2::seconds(stamp);
    if (t < 1 || t <= lastSampleTime_ || t > utcNow_ + 3 || utcNow_ - t > 30) return;
    JsonArrayConst readings = o["readings"].as<JsonArrayConst>();
    if (readings.size() > 11) return;
    double sum = 0, foundLux = NAN;
    bool seen[5] = {false,false,false,false,false};
    unsigned count = 0;
    for (JsonVariantConst row : readings) {
      if (!row.is<JsonObjectConst>()) return;
      JsonObjectConst r = row.as<JsonObjectConst>();
      if (r.size()!=2 || !r["sensor_identifier"].is<const char*>()) return;
      JsonVariantConst n = r["value"];
      if (n.is<bool>() || !(n.is<double>() || n.is<float>() || n.is<int>() || n.is<long>())) return;
      const double v = n.as<double>();
      if (!isfinite(v)) return;
      const char* id = r["sensor_identifier"].as<const char*>();
      if (indoorSource_) {
        for (int i=0;i<5;i++) if (!strcmp(id,indoorIds_[i])) {
          if (seen[i] || v < -40 || v > 80) return;
          seen[i]=true; sum+=v; count++;
        }
      } else if (!strcmp(id,"outdoor_light_lux")) {
        if (isfinite(foundLux) || v < 0 || v > 65535) return;
        foundLux=v;
      }
    }
    // A partial indoor batch must invalidate the previous mean immediately.
    if (indoorSource_ && count != 5) { available_=false; value_=NAN; lastSampleTime_=t; return; }
    if (!indoorSource_ && !isfinite(foundLux)) { available_=false; value_=NAN; lastSampleTime_=t; return; }
    value_ = indoorSource_ ? sum/5.0 : foundLux;
    lastSampleTime_ = t;
    receivedAt_ = millis();
    available_ = true;
    if (indoorSource_) Serial.printf("[PEER] Indoor average %.2f C (5/5 DHT22)\n",value_);
    else Serial.printf("[PEER] Outdoor BH1750 %.1f lux\n",value_);
  }
public:
  explicit Mirror(bool indoorSource): indoorSource_(indoorSource) {}
  void begin(const char* peerId) {
    if (!peerId || !*peerId) return;
    // Exact topic only. No wildcard subscriptions, no cross-coop scope.
    snprintf(topic_,sizeof(topic_),"smart-kandang/coops/%lu/devices/%s/telemetry",
      (unsigned long)FW_COOP_ID,peerId);
    socket_.setTimeout(FW_NETWORK_TIMEOUT_MS);
    mqtt_.begin(FW_MQTT_HOST,FW_MQTT_PORT,socket_);
    mqtt_.setOptions(20,true,FW_NETWORK_TIMEOUT_MS);
    mqtt_.dropOverflow(true);
    mqtt_.onMessageAdvanced([this](MQTTClient*,char* t,char* b,int n){receive(t,b,n);});
  }
  void tick(bool primaryConnected, bool clockOk, int64_t nowUtc) {
    clockOk_=clockOk;
    utcNow_=nowUtc;
    if (!primaryConnected || !clockOk || !topic_[0]) {
      if (mqtt_.connected()) mqtt_.disconnect();
      subscribed_=false;
      available_=false;
      value_=NAN;
      return;
    }
    if (!mqtt_.connected()) {
      subscribed_=false;
      available_=false;
      if (!firstAttempt_ && uint32_t(millis()-lastAttempt_) < 10000UL) return;
      firstAttempt_=false;
      lastAttempt_=millis();
      char id[64];
#if defined(ESP32)
      snprintf(id,sizeof(id),"peer-%s-%08lx",indoorSource_?"out":"in",
               (unsigned long)(uint32_t)ESP.getEfuseMac());
#elif defined(ESP8266)
      snprintf(id,sizeof(id),"peer-%s-%08lx",indoorSource_?"out":"in",
               (unsigned long)ESP.getChipId());
#endif
      if (!mqtt_.connect(id,FW_MQTT_USERNAME,FW_MQTT_PASSWORD)) {
        Serial.println("[PEER] Separate read-only MQTT connection failed (broker/ACL/credentials)");
        return;
      }
      if (!mqtt_.subscribe(topic_,1)) {
        Serial.println("[PEER] Subscribe rejected; check broker ACL for peer telemetry");
        mqtt_.disconnect();
        return;
      }
      subscribed_=true;
      Serial.print("[PEER] Subscribed: "); Serial.println(topic_);
    }
    if (!mqtt_.loop()) { subscribed_=false; available_=false; }
  }
  double freshValue() const {
    return available_ && subscribed_ && mqtt_.connected() &&
           uint32_t(millis()-receivedAt_) < 30000UL ? value_ : NAN;
  }
};
} // namespace poultriq_peer
