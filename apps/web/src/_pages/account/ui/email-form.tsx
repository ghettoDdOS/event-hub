"use client";

import {
  emailAddressSchema,
  displayNameSchema,
  newPasswordSchema,
} from "@eventhub/api-client/schemas";
import { Button } from "@eventhub/ui/button";
import { Field, FieldError, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import { useForm } from "@tanstack/react-form";
import { useEffect, useId, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import type { Locale } from "../../../shared/i18n";
import type en from "../../../shared/i18n/messages/en.json";
import { rememberReturn } from "../model/proof";

const schemas = { name: displayNameSchema, email: emailAddressSchema, password: newPasswordSchema };

export function EmailForm({
  mode,
  locale,
  destination,
  messages,
}: {
  mode: "register" | "resend" | "recover";
  locale: Locale;
  destination: string;
  messages: typeof en.AccountMail;
}) {
  const id = useId();
  const request = useRef<AbortController | null>(null);
  const element = useRef<HTMLFormElement>(null);
  const [sentEmail, setSentEmail] = useState<string | null>(null);
  const [status, setStatus] = useState<"form" | "sent" | "error">("form");
  useEffect(() => () => request.current?.abort(), []);

  const form = useForm({
    defaultValues: { name: "", email: "", password: "" },
    onSubmitInvalid: () =>
      element.current?.querySelector<HTMLInputElement>('[aria-invalid="true"]')?.focus(),
    onSubmit: async ({ value }) => {
      const email = emailAddressSchema.parse(value.email);
      const sent = await send(
        email,
        mode === "register"
          ? {
              name: displayNameSchema.parse(value.name),
              password: newPasswordSchema.parse(value.password),
            }
          : undefined,
      );
      if (sent) form.reset();
    },
  });
  async function send(email: string, registration?: { name: string; password: string }) {
    if (request.current) return;
    const controller = new AbortController();
    const { signal } = controller;
    request.current = controller;
    try {
      const api = createWebBrowserApi();
      const { token } = await api.getCsrfContext({ signal });
      const options = { csrfToken: token, signal };
      if (registration) await api.registerAccount({ ...registration, email, locale }, options);
      else if (mode === "recover") await api.requestPasswordRecovery({ email, locale }, options);
      else await api.requestAccountEmailVerification({ email, locale }, options);
      if (!signal.aborted) {
        rememberReturn(mode === "recover" ? "reset" : "verify", destination, locale);
        setSentEmail(email);
        setStatus("sent");
        return true;
      }
    } catch {
      if (!signal.aborted) setStatus("error");
    } finally {
      request.current = null;
    }
  }
  const [resending, setResending] = useState(false);
  if (sentEmail)
    return (
      <div className="max-w-md space-y-4">
        <p role="status">{messages.sent}</p>
        {status === "error" && <p role="alert">{messages.error}</p>}
        <Button
          type="button"
          variant="outline"
          disabled={resending}
          className="min-h-12"
          onClick={async () => {
            if (request.current) return;
            setResending(true);
            await send(sentEmail);
            setResending(false);
          }}
        >
          {resending ? messages.pending : messages.resend}
        </Button>
      </div>
    );

  return (
    <form
      ref={element}
      method="post"
      noValidate
      className="flex max-w-md flex-col gap-5"
      onSubmit={(event) => {
        event.preventDefault();
        if (!form.state.isSubmitting) void form.handleSubmit();
      }}
    >
      <form.Subscribe selector={(state) => state.isSubmitting}>
        {(pending) => (
          <>
            {(mode === "register"
              ? (["name", "email", "password"] as const)
              : (["email"] as const)
            ).map((name) => (
              <form.Field name={name} key={name} validators={{ onSubmit: schemas[name] }}>
                {(field) => {
                  const invalid = field.state.meta.errors.length > 0;
                  const inputId = `${id}-${name}`;
                  return (
                    <Field data-invalid={invalid || undefined}>
                      <FieldLabel htmlFor={inputId}>{messages[name]}</FieldLabel>
                      <Input
                        id={inputId}
                        name={name}
                        type={name === "name" ? "text" : name}
                        required
                        readOnly={pending}
                        autoComplete={name === "password" ? "new-password" : name}
                        className="min-h-12"
                        value={field.state.value}
                        onBlur={field.handleBlur}
                        onChange={(event) => field.handleChange(event.target.value)}
                        aria-invalid={invalid}
                        aria-describedby={invalid ? `${inputId}-error` : undefined}
                      />
                      {invalid && (
                        <FieldError id={`${inputId}-error`}>{messages[`${name}Error`]}</FieldError>
                      )}
                    </Field>
                  );
                }}
              </form.Field>
            ))}
            {status === "error" && <p role="alert">{messages.error}</p>}
            <Button type="submit" disabled={pending} className="min-h-12 self-start">
              {pending ? messages.pending : mode === "register" ? messages.register : messages.send}
            </Button>
          </>
        )}
      </form.Subscribe>
    </form>
  );
}
