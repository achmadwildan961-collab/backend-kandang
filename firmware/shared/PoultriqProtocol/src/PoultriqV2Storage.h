#pragma once
// Include after platform Preferences.h. Distinct namespace: never migrate/overwrite V1 NVS.
namespace poultry {
class V2BoardStorage {
#if defined(ESP32)
  Preferences preferences_;
  bool open_ = false;
#endif
public:
  bool begin() {
#if defined(ESP32)
    return open_ = preferences_.begin("poultriq-v2", false);
#else
    return false; // Outdoor has no authority or persistent control configuration.
#endif
  }
  bool read(char *out, size_t cap, size_t &n) {
    n = 0;
#if defined(ESP32)
    if (!open_)
      return false;
    n = preferences_.getBytesLength("config");
    if (!n)
      return !preferences_.isKey("config");
    if (n >= cap || preferences_.getBytes("config", out, n) != n)
      return false;
    out[n] = 0;
    return true;
#else
    (void)out;
    (void)cap;
    return false;
#endif
  }
  bool write(const char *raw, size_t n) {
#if defined(ESP32)
    return open_ && n > 0 && n < 2048 && preferences_.putBytes("config", raw, n) == n;
#else
    (void)raw;
    (void)n;
    return false;
#endif
  }
};
} // namespace poultry
