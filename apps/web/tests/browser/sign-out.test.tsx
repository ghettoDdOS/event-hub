import { flushSync } from "react-dom";
import { createRoot } from "react-dom/client";
import { expect, it, vi } from "vitest";
import { page } from "vitest/browser";

import { SignOutButton } from "../../src/_pages/account/ui/sign-out-button";

it("waits for logout before leaving the private view", async () => {
  const node = document.createElement("div");
  document.body.append(node);
  const root = createRoot(node);
  const response = Promise.withResolvers<void>();
  const getCsrfContext = vi.fn(async () => ({ token: "session-token" }));
  const logoutAccount = vi.fn(() => response.promise);
  const onSuccess = vi.fn();
  try {
    flushSync(() =>
      root.render(
        <SignOutButton
          messages={{ submit: "Sign out", pending: "Signing out", error: "Try again" }}
          destination="/en"
          client={{ getCsrfContext, logoutAccount }}
          onSuccess={onSuccess}
        />,
      ),
    );
    await page.getByRole("button", { name: "Sign out" }).click();
    await expect.element(page.getByRole("button", { name: "Signing out" })).toBeDisabled();
    expect(onSuccess).not.toHaveBeenCalled();
    expect(logoutAccount).toHaveBeenCalledExactlyOnceWith({
      csrfToken: "session-token",
      signal: expect.any(AbortSignal),
    });
    response.resolve();
    await expect.poll(() => onSuccess.mock.calls).toEqual([["/en"]]);
  } finally {
    flushSync(() => root.unmount());
    node.remove();
  }
});
