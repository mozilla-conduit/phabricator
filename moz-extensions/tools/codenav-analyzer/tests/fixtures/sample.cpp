#include "mozilla/dom/Element.h"

namespace mozilla {
namespace dom {

class Foo : public nsISupports {
 public:
  NS_DECL_ISUPPORTS
  void Bar(int aCount);
  void Bar(const nsAString& aName);
 private:
  RefPtr<Element> mElement;
  int mCount = 0;
};

NS_IMPL_ISUPPORTS(Foo, nsISupports)

void Foo::Bar(int aCount) {
  int a = aCount;
  for (int i = 0; i < a; i++) {
    mCount += i;
  }
  mElement->SetAttr(nullptr);
  RefPtr<Element> e = mElement;
  e->Focus();
  auto cb = [&](int x) { return x + a; };
  dom::Helper::Run(cb(1));
}

void Foo::Bar(const nsAString& aName) {
  // "a" is not a local here.
  a = 1;
  Bar(1);
}

}  // namespace dom
}  // namespace mozilla
