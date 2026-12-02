#include "../indoor_esp32/PeerPreview.h"
#include <cassert>
using namespace poultriq_peer;
int main(){
  Preview p=Preview::Unknown;
  p=lightPreview(20,p,true);assert(p==Preview::On);
  p=lightPreview(100,p,true);assert(p==Preview::On);
  p=lightPreview(200,p,true);assert(p==Preview::Off);
  p=lightPreview(100,p,true);assert(p==Preview::Off);
  p=lightPreview(-1,p,true);assert(p==Preview::Unknown);
  p=lightPreview(20,p,false);assert(p==Preview::Unknown);
  p=lightPreview(NAN,p,true);assert(p==Preview::Unknown);
  p=lightPreview(50,Preview::Unknown,true);assert(p==Preview::Unknown);
  p=lightPreview(150,Preview::Unknown,true);assert(p==Preview::Unknown);
  return 0;
}
