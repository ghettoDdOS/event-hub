"use client";

import { ApiClientError } from "@eventhub/api-client";
import {
  displayNameSchema,
  emailAddressSchema,
  newPasswordSchema,
} from "@eventhub/api-client/schemas";
import { Button, ButtonLink } from "@eventhub/ui/button";
import { Field, FieldError, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import { useForm } from "@tanstack/react-form";
import { useEffect, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import { loginHref } from "../../../shared/auth/return-context";
import type { Locale } from "../../../shared/i18n";
import type en from "../../../shared/i18n/messages/en.json";
import { parseAccountProof } from "../model/proof";

export type MailMode = "register" | "resend" | "recover" | "verify" | "reset";
const schemas = { name: displayNameSchema, email: emailAddressSchema, password: newPasswordSchema };
const autocomplete = { name: "name", email: "email", password: "new-password" } as const;

export function MailForm({
  mode,
  locale,
  messages,
  account,
}: {
  mode: MailMode;
  locale: Locale;
  messages: typeof en.AccountMail;
  account: typeof en.Account;
}) {
  const isProof = mode === "verify" || mode === "reset";
  const [stage, setStage] = useState<"loading" | "ready" | "invalid" | "done">("loading");
  const [error, setError] = useState<"unavailable" | "rateLimited" | null>(null);
  const proof = useRef<string | null | undefined>(undefined);
  const request = useRef<AbortController | null>(null);
  const panel = useRef<HTMLFormElement>(null);
  const invalidProof = useRef<HTMLParagraphElement>(null);

  useEffect(() => {
    if (stage === "invalid") invalidProof.current?.focus();
  }, [stage]);
  useEffect(() => {
    if (isProof && proof.current === undefined) {
      proof.current = parseAccountProof(window.location.hash);
      if (window.location.hash) {
        window.history.replaceState(
          window.history.state,
          "",
          window.location.pathname + window.location.search,
        );
      }
    }
    let active = true;
    queueMicrotask(() => {
      if (active) setStage(isProof && !proof.current ? "invalid" : "ready");
    });
    return () => {
      active = false;
      request.current?.abort();
    };
  }, [isProof]);

  const form = useForm({
    defaultValues: { name: "", email: "", password: "" },
    onSubmitInvalid: () =>
      panel.current?.querySelector<HTMLInputElement>("input[aria-invalid=true]")?.focus(),
    onSubmit: async ({ value }) => {
      if (request.current || stage !== "ready") return;
      const controller = new AbortController();
      request.current = controller;
      const { signal } = controller;
      setError(null);
      try {
        const api = createWebBrowserApi();
        const { token } = await api.getCsrfContext({ signal });
        const options = { csrfToken: token, signal };
        const mail = { email: value.email, locale };
        if (mode === "register")
          await api.registerAccount(
            { ...mail, name: value.name, password: value.password },
            options,
          );
        else if (mode === "resend") await api.requestAccountEmailVerification(mail, options);
        else if (mode === "recover") await api.requestPasswordRecovery(mail, options);
        else if (proof.current) {
          const input = { proof: proof.current, password: value.password };
          if (mode === "verify") await api.verifyAccountEmail(input, options);
          else await api.resetAccountPassword(input, options);
        } else return;
        if (signal.aborted) return;
        proof.current = null;
        form.reset();
        setStage("done");
      } catch (failure) {
        if (signal.aborted) return;
        if (failure instanceof ApiClientError && failure.problem?.code === "INVALID_PROOF") {
          proof.current = null;
          form.reset();
          setStage("invalid");
        } else {
          setError(
            failure instanceof ApiClientError && failure.status === 429
              ? "rateLimited"
              : "unavailable",
          );
        }
      } finally {
        request.current = null;
      }
    },
  });
  const fields: (keyof typeof schemas)[] =
    mode === "register" ? ["name", "email", "password"] : isProof ? ["password"] : ["email"];
  const requestAgain = mode === "verify" ? "resend-verification" : "forgot-password";
  return (
    <div className="mt-5 grid max-w-md gap-5">
      {stage === "invalid" ? (
        <>
          <div role="alert">
            <p ref={invalidProof} tabIndex={-1}>
              {messages.invalidProof}
            </p>
          </div>
          <ButtonLink href={`/${locale}/${requestAgain}`} variant="outline">
            {messages.requestAgain}
          </ButtonLink>
        </>
      ) : stage === "done" ? (
        <p role="status">
          {mode === "verify"
            ? messages.verified
            : mode === "reset"
              ? messages.changed
              : messages.sent}
        </p>
      ) : (
        <form
          ref={panel}
          method="post"
          noValidate
          aria-labelledby="content"
          className="grid gap-5"
          onSubmit={(event) => {
            event.preventDefault();
            if (stage === "ready" && !form.state.isSubmitting) void form.handleSubmit();
          }}
        >
          <form.Subscribe selector={(state) => state.isSubmitting}>
            {(pending) => (
              <>
                {fields.map((name) => (
                  <form.Field key={name} name={name} validators={{ onSubmit: schemas[name] }}>
                    {(field) => {
                      const invalid = field.state.meta.errors.length > 0;
                      const id = `account-mail-${name}`;
                      return (
                        <Field data-invalid={invalid || undefined}>
                          <FieldLabel htmlFor={id}>
                            {name === "password"
                              ? messages.newPassword
                              : name === "email"
                                ? account.email
                                : messages.name}
                          </FieldLabel>
                          <Input
                            id={id}
                            type={name === "name" ? "text" : name}
                            name={name}
                            autoComplete={autocomplete[name]}
                            required
                            readOnly={pending}
                            spellCheck={name === "name"}
                            className="min-h-12 text-base md:text-base"
                            aria-invalid={invalid || undefined}
                            aria-describedby={invalid ? `${id}-error` : undefined}
                            value={field.state.value}
                            onBlur={field.handleBlur}
                            onChange={(event) => {
                              field.handleChange(event.target.value);
                              setError(null);
                            }}
                          />
                          {invalid && (
                            <FieldError id={`${id}-error`}>
                              {name === "email"
                                ? account.invalidEmail
                                : name === "name"
                                  ? messages.invalidName
                                  : messages.invalidPassword}
                            </FieldError>
                          )}
                        </Field>
                      );
                    }}
                  </form.Field>
                ))}
                {error && <p role="alert">{account[error]}</p>}
                <Button
                  type="submit"
                  className="min-h-12 justify-self-start"
                  disabled={pending || stage !== "ready"}
                >
                  {pending ? messages.pending : messages[mode]}
                </Button>
              </>
            )}
          </form.Subscribe>
        </form>
      )}
      <a href={loginHref(locale)} className="justify-self-start">
        {account.signIn}
      </a>
    </div>
  );
}
