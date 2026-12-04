"use client";

import { ApiClientError } from "@eventhub/api-client";
import { loginInputSchema } from "@eventhub/api-client/schemas";
import { Button, ButtonLink } from "@eventhub/ui/button";
import { Field, FieldError, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import { useForm } from "@tanstack/react-form";
import { Eye, LogIn, LogOut } from "lucide-react";
import { useEffect, useRef, useState, useSyncExternalStore } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import {
  safeReturnPath,
  saveReturnContext,
  takeReturnContext,
} from "../../../shared/auth/return-context";
import type { Locale } from "../../../shared/i18n";
import type en from "../../../shared/i18n/messages/en.json";

type State =
  | { kind: "guest" | "unavailable" }
  | { kind: "account"; name: string; verified: boolean };
type Feedback = "invalidCredentials" | "rateLimited" | "unavailable" | "signOutError";

const subscribeToHydration = () => () => {};
const browserSnapshot = () => true;
const serverSnapshot = () => false;

export function AccountActions({
  locale,
  path,
  useStoredContext,
  state,
  messages,
}: {
  locale: Locale;
  path: string | null;
  useStoredContext: boolean;
  state: State;
  messages: typeof en.Account;
}) {
  const catalog = `/${locale}`;
  const request = useRef<AbortController | null>(null);
  const email = useRef<HTMLInputElement>(null);
  const password = useRef<HTMLInputElement>(null);
  const privateContent = useRef<HTMLDivElement>(null);
  const [feedback, setFeedback] = useState<Feedback | null>(null);
  const [signingOut, setSigningOut] = useState(false);
  const [unverified, setUnverified] = useState(false);
  const [showPassword, setShowPassword] = useState(false);
  const ready = useSyncExternalStore(subscribeToHydration, browserSnapshot, serverSnapshot);

  useEffect(() => {
    if (!useStoredContext) saveReturnContext(locale, path);
    return () => request.current?.abort();
  }, [locale, path, useStoredContext]);

  const signedIn = state.kind === "account" || unverified;
  useEffect(() => {
    if (!signedIn) return;
    const content = privateContent.current;
    const hide = () => {
      if (content) content.hidden = true;
    };
    const recheck = (event: PageTransitionEvent) => {
      if (event.persisted) window.location.reload();
    };
    window.addEventListener("pagehide", hide);
    window.addEventListener("pageshow", recheck);
    return () => {
      window.removeEventListener("pagehide", hide);
      window.removeEventListener("pageshow", recheck);
    };
  }, [signedIn]);

  function continueToBooking() {
    const saved = takeReturnContext(locale);
    window.location.replace(
      safeReturnPath(locale, path) ?? (useStoredContext ? saved : null) ?? catalog,
    );
  }

  async function signOut() {
    if (request.current) return;
    const controller = new AbortController();
    request.current = controller;
    const { signal } = controller;
    setSigningOut(true);
    setFeedback(null);
    try {
      const api = createWebBrowserApi();
      const { token } = await api.getCsrfContext({ signal });
      await api.logoutAccount({ csrfToken: token, signal });
      if (signal.aborted) return;
      saveReturnContext(locale, null);
      if (privateContent.current) privateContent.current.hidden = true;
      window.location.replace(catalog);
    } catch {
      if (!signal.aborted) {
        setFeedback("signOutError");
        setSigningOut(false);
      }
    } finally {
      request.current = null;
    }
  }

  const form = useForm({
    defaultValues: { email: "", password: "" },
    validators: { onSubmit: loginInputSchema },
    onSubmitInvalid: () =>
      (form.getFieldMeta("email")?.errors.length ? email : password).current?.focus(),
    onSubmit: async ({ value }) => {
      if (request.current) return;
      const controller = new AbortController();
      request.current = controller;
      const { signal } = controller;
      setFeedback(null);
      try {
        const api = createWebBrowserApi();
        const { token } = await api.getCsrfContext({ signal });
        const { account } = await api.loginAccount(loginInputSchema.parse(value), {
          csrfToken: token,
          signal,
        });
        if (signal.aborted) return;
        form.reset();
        if (account.emailVerified) continueToBooking();
        else setUnverified(true);
      } catch (error) {
        if (!signal.aborted) {
          const code = error instanceof ApiClientError ? error.problem?.code : undefined;
          const limited = error instanceof ApiClientError && error.status === 429;
          setFeedback(
            code === "INVALID_CREDENTIALS"
              ? "invalidCredentials"
              : limited
                ? "rateLimited"
                : "unavailable",
          );
        }
      } finally {
        request.current = null;
      }
    },
  });

  if (state.kind === "unavailable") {
    return (
      <p className="mt-4" role="alert">
        {messages.unavailable}
      </p>
    );
  }
  if (signedIn) {
    return (
      <div ref={privateContent} className="mt-4">
        {state.kind === "account" && <p className="break-words">{state.name}</p>}
        {(unverified || (state.kind === "account" && !state.verified)) && (
          <p role="status">{messages.unverified}</p>
        )}
        {(unverified || (state.kind === "account" && !state.verified)) && (
          <a href={`/${locale}/resend-verification`}>{messages.resendVerification}</a>
        )}
        {feedback && (
          <p role="alert" className="mt-3">
            {messages[feedback]}
          </p>
        )}
        <div className="mt-5 flex flex-wrap gap-3">
          {state.kind === "account" && state.verified && path && (
            <Button type="button" className="min-h-12" onClick={continueToBooking}>
              {messages.continue}
            </Button>
          )}
          <Button
            type="button"
            variant="outline"
            className="min-h-12"
            disabled={!ready || signingOut}
            onClick={() => void signOut()}
          >
            <LogOut aria-hidden="true" />
            {signingOut ? messages.signingOut : messages.signOut}
          </Button>
        </div>
      </div>
    );
  }
  return (
    <form
      method="post"
      noValidate
      aria-labelledby="content"
      className="mt-6 grid max-w-md gap-5"
      onSubmit={(event) => {
        event.preventDefault();
        if (ready && !form.state.isSubmitting) void form.handleSubmit();
      }}
    >
      <form.Subscribe selector={(value) => value.isSubmitting}>
        {(pending) => (
          <>
            <form.Field name="email">
              {(field) => {
                const invalid = field.state.meta.errors.length > 0;
                return (
                  <Field data-invalid={invalid || undefined}>
                    <FieldLabel htmlFor="login-email">{messages.email}</FieldLabel>
                    <Input
                      ref={email}
                      id="login-email"
                      name={field.name}
                      type="email"
                      autoComplete="username"
                      spellCheck={false}
                      enterKeyHint="next"
                      required
                      readOnly={pending}
                      className="min-h-12 text-base md:text-base"
                      aria-invalid={invalid || undefined}
                      aria-describedby={invalid ? "login-email-error" : undefined}
                      value={field.state.value}
                      onBlur={field.handleBlur}
                      onChange={(event) => {
                        field.handleChange(event.target.value);
                        setFeedback(null);
                      }}
                    />
                    {invalid && (
                      <FieldError id="login-email-error">{messages.invalidEmail}</FieldError>
                    )}
                  </Field>
                );
              }}
            </form.Field>
            <form.Field name="password">
              {(field) => {
                const invalid = field.state.meta.errors.length > 0;
                return (
                  <Field data-invalid={invalid || undefined}>
                    <FieldLabel htmlFor="login-password">{messages.password}</FieldLabel>
                    <div className="grid grid-cols-[minmax(0,1fr)_auto] gap-2">
                      <Input
                        ref={password}
                        id="login-password"
                        name={field.name}
                        type={showPassword ? "text" : "password"}
                        autoComplete="current-password"
                        enterKeyHint="go"
                        required
                        readOnly={pending}
                        className="min-h-12 text-base md:text-base"
                        aria-invalid={invalid || undefined}
                        aria-describedby={invalid ? "login-password-error" : undefined}
                        value={field.state.value}
                        onBlur={field.handleBlur}
                        onChange={(event) => {
                          field.handleChange(event.target.value);
                          setFeedback(null);
                        }}
                      />
                      <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        className="size-12"
                        aria-label={messages.showPassword}
                        title={messages.showPassword}
                        aria-pressed={showPassword}
                        onClick={() => setShowPassword((visible) => !visible)}
                      >
                        <Eye aria-hidden="true" />
                      </Button>
                    </div>
                    {invalid && (
                      <FieldError id="login-password-error">{messages.invalidPassword}</FieldError>
                    )}
                  </Field>
                );
              }}
            </form.Field>
            {feedback && <p role="alert">{messages[feedback]}</p>}
            <div className="flex flex-wrap gap-3">
              <Button type="submit" disabled={!ready || pending} className="min-h-12">
                <LogIn aria-hidden="true" />
                {pending ? messages.signingIn : messages.signIn}
              </Button>
              <ButtonLink href={catalog} variant="ghost" className="min-h-12">
                {messages.catalog}
              </ButtonLink>
            </div>
            <div className="flex flex-wrap gap-x-5 gap-y-2">
              <a href={`/${locale}/register`}>{messages.register}</a>
              <a href={`/${locale}/forgot-password`}>{messages.forgotPassword}</a>
              <a href={`/${locale}/resend-verification`}>{messages.resendVerification}</a>
            </div>
          </>
        )}
      </form.Subscribe>
    </form>
  );
}
