#pragma once
// Pure testable preview logic. NEVER physical GPIO verification.
#include <math.h>
namespace poultriq_peer {
enum class Preview : int { Unknown=-1, Off=0, On=1 };
inline Preview lightPreview(double lux, Preview previous, bool fresh) {
  if (!fresh || !isfinite(lux) || lux < 0 || lux > 65535) return Preview::Unknown;
  if (lux < 50.0) return Preview::On;
  if (lux > 150.0) return Preview::Off;
  return previous;
}
inline const char* name(Preview state) {
  return state==Preview::On?"ON":state==Preview::Off?"OFF":"--";
}
} // namespace poultriq_peer
