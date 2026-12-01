import { flushSync } from "react-dom";
import { createRoot } from "react-dom/client";
import { expect, it, vi } from "vitest";
import { page } from "vitest/browser";

import { SignInForm } from "../../src/_pages/account/ui/sign-in-form";
import en from "../../src/shared/i18n/messages/en.json";

it("uses a guest CSRF token and preserves the exact password before continuing", async () => {
  const node = document.createElement("div");
  document.body.append(node);
  const root = createRoot(node);
  const getCsrfContext = vi.fn(async () => ({ token: "guest-token" }));
  const loginAccount = vi.fn();
  const onSuccess = vi.fn();
  try {
    flushSync(() =>
      root.render(
        <SignInForm
          messages={en.SignIn}
          destination="/en"
          client={{ getCsrfContext, loginAccount }}
          onSuccess={onSuccess}
        />,
      ),
    );
    await page.getByRole("textbox", { name: "Email address" }).fill("person@example.test");
    await page.getByRole("textbox", { name: "Password", exact: true }).fill(" exact password ");
    await page.getByRole("button", { name: "Sign in" }).click();
    await expect.poll(() => onSuccess.mock.calls).toEqual([["/en"]]);
    expect(loginAccount).toHaveBeenCalledExactlyOnceWith(
      { email: "person@example.test", password: " exact password " },
      { csrfToken: "guest-token", signal: expect.any(AbortSignal) },
    );
  } finally {
    flushSync(() => root.unmount());
    node.remove();
  }
});
