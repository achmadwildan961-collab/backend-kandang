#pragma once
#include "PoultriqIntegrity.h"

namespace poultry {
namespace signedwire {
inline int hex(char c) {
  return c >= '0' && c <= '9' ? c - '0' : (c >= 'a' && c <= 'f' ? c - 'a' + 10 : -1);
}
inline bool keyValid(const char *key) {
  if (!key || strlen(key) != 64)
    return false;
  for (unsigned i = 0; i < 64; ++i)
    if (hex(key[i]) < 0)
      return false;
  return true;
}
inline bool mac(const char *topic, const char *raw, size_t len, const char *direction,
                const char *key, char out[65]) {
  if (!keyValid(key) || !topic || !raw || (!same(direction, "up") && !same(direction, "down")))
    return false;
  Sha256 inner;
  for (unsigned i = 0; i < 64; ++i)
    inner.add(uint8_t(key[i]) ^ 0x36);
  inner.add("poultriq-e1\n", 12);
  inner.add(direction, strlen(direction));
  inner.add('\n');
  inner.add(topic, strlen(topic));
  inner.add('\n');
  const char *suffix = strstr(topic, "/integration/v2/");
  if (!suffix)
    return false;
  bool config = same(suffix + 16, "config/threshold");
  inner.add(config ? "1\n" : "0\n", 2);
  inner.add(raw, len);
  char digest[65];
  inner.finish(digest);
  Sha256 outer;
  for (unsigned i = 0; i < 64; ++i)
    outer.add(uint8_t(key[i]) ^ 0x5c);
  for (unsigned i = 0; i < 32; ++i)
    outer.add(uint8_t((hex(digest[i * 2]) << 4) | hex(digest[i * 2 + 1])));
  outer.finish(out);
  return true;
}
inline bool route(const char *logical, char *out, size_t cap) {
  const char *p = strstr(logical, "/integration/v2/");
  if (!p || strstr(p, "/signed/"))
    return false;
  int n = snprintf(out, cap, "%.*s/integration/v2/signed/%s", int(p - logical), logical, p + 16);
  return n > 0 && size_t(n) < cap;
}
inline bool logical(const char *wire, char *out, size_t cap) {
  const char *p = strstr(wire, "/integration/v2/signed/");
  if (!p)
    return false;
  int n = snprintf(out, cap, "%.*s/integration/v2/%s", int(p - wire), wire, p + 23);
  return n > 0 && size_t(n) < cap;
}
inline bool frame(const char *topic, const char *raw, const char *direction, const char *key,
                  char *out, size_t cap) {
  size_t n = strlen(raw);
  if (n + 65 > 2048 || n + 66 > cap || !mac(topic, raw, n, direction, key, out))
    return false;
  out[64] = '\n';
  memcpy(out + 65, raw, n + 1);
  return true;
}
inline bool verify(const char *topic, const char *frame, size_t len, const char *direction,
                   const char *key) {
  if (len <= 65 || len > 2048 || frame[64] != '\n')
    return false;
  char expected[65];
  if (!mac(topic, frame + 65, len - 65, direction, key, expected))
    return false;
  unsigned mismatch = 0;
  for (unsigned i = 0; i < 64; ++i)
    mismatch |= uint8_t(frame[i]) ^ uint8_t(expected[i]);
  return mismatch == 0;
}
} // namespace signedwire
} // namespace poultry
