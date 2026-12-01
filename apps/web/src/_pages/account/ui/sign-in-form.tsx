"use client";

import { ApiClientError, type EventHubClient } from "@eventhub/api-client";
import { loginInputSchema } from "@eventhub/api-client/schemas";
import { Button } from "@eventhub/ui/button";
import { Field, FieldError, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import { useForm } from "@tanstack/react-form";
import { useEffect, useId, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import type en from "../../../shared/i18n/messages/en.json";

function continueTo(destination: string) {
  window.location.replace(destination);
}

export function SignInForm({
  messages,
  destination,
  client,
  onSuccess = continueTo,
}: {
  messages: typeof en.SignIn;
  destination: string;
  client?: Pick<EventHubClient, "getCsrfContext" | "loginAccount">;
  onSuccess?: (destination: string) => void;
}) {
  const id = useId();
  const request = useRef<AbortController | null>(null);
  const element = useRef<HTMLFormElement>(null);
  const [failure, setFailure] = useState<"credentials" | "unavailable" | null>(null);
  useEffect(() => () => request.current?.abort(), []);

  const form = useForm({
    defaultValues: { email: "", password: "" },
    validators: { onSubmit: loginInputSchema },
    onSubmitInvalid: () =>
      element.current?.querySelector<HTMLInputElement>('[aria-invalid="true"]')?.focus(),
    onSubmit: async ({ value }) => {
      const controller = new AbortController();
      request.current = controller;
      setFailure(null);
      try {
        const input = loginInputSchema.parse(value);
        const api = client ?? createWebBrowserApi();
        const { token } = await api.getCsrfContext({ signal: controller.signal });
        await api.loginAccount(input, { csrfToken: token, signal: controller.signal });
        if (!controller.signal.aborted) onSuccess(destination);
      } catch (error) {
        if (!controller.signal.aborted)
          setFailure(
            error instanceof ApiClientError && error.problem?.code === "INVALID_CREDENTIALS"
              ? "credentials"
              : "unavailable",
          );
      } finally {
        if (request.current === controller) request.current = null;
      }
    },
  });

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
            {(["email", "password"] as const).map((name) => (
              <form.Field name={name} key={name}>
                {(field) => {
                  const invalid = field.state.meta.errors.length > 0;
                  const inputId = `${id}-${name}`;
                  return (
                    <Field data-invalid={invalid || undefined}>
                      <FieldLabel htmlFor={inputId}>{messages[name]}</FieldLabel>
                      <Input
                        id={inputId}
                        name={name}
                        type={name}
                        required
                        readOnly={pending}
                        autoComplete={name === "email" ? "username" : "current-password"}
                        className="min-h-12"
                        value={field.state.value}
                        onBlur={field.handleBlur}
                        onChange={(event) => {
                          field.handleChange(event.target.value);
                          setFailure(null);
                        }}
                        aria-invalid={invalid}
                        aria-describedby={invalid ? `${inputId}-error` : undefined}
                      />
                      {invalid && (
                        <FieldError id={`${inputId}-error`}>
                          {name === "email" ? messages.invalidEmail : messages.invalidPassword}
                        </FieldError>
                      )}
                    </Field>
                  );
                }}
              </form.Field>
            ))}
            {failure && <p role="alert">{messages[failure]}</p>}
            <Button type="submit" disabled={pending} className="min-h-12 self-start">
              {pending ? messages.pending : messages.title}
            </Button>
          </>
        )}
      </form.Subscribe>
    </form>
  );
}
