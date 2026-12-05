"use client";

import { ApiClientError } from "@eventhub/api-client";
import { newPasswordSchema } from "@eventhub/api-client/schemas";
import { Button } from "@eventhub/ui/button";
import { Field, FieldError, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import { useForm } from "@tanstack/react-form";
import Link from "next/link";
import { useEffect, useId, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import type { Locale } from "../../../shared/i18n";
import type en from "../../../shared/i18n/messages/en.json";
import { readProof, takeReturn } from "../model/proof";

export function ProofForm({
  mode,
  messages,
  locale,
  retry,
}: {
  mode: "verify" | "reset";
  messages: typeof en.AccountProof;
  locale: Locale;
  retry: string;
}) {
  const [status, setStatus] = useState<"loading" | "ready" | "invalid" | "error" | "done">(
    "loading",
  );
  const proof = useRef<string | null | undefined>(undefined);
  const request = useRef<AbortController | null>(null);
  const input = useRef<HTMLInputElement>(null);
  const invalidMessage = useRef<HTMLParagraphElement>(null);
  const id = useId();
  const [continueHref, setContinueHref] = useState(`/${locale}/sign-in`);
  useEffect(() => {
    if (proof.current === undefined) {
      proof.current = readProof(window.location.hash);
      if (window.location.hash)
        history.replaceState(history.state, "", location.pathname + location.search);
    }
    setStatus(proof.current ? "ready" : "invalid");
    return () => request.current?.abort();
  }, []);
  useEffect(() => {
    if (status === "invalid") invalidMessage.current?.focus();
  }, [status]);

  const form = useForm({
    defaultValues: { password: "" },
    onSubmitInvalid: () => input.current?.focus(),
    onSubmit: async ({ value }) => {
      if (!proof.current || request.current) return;
      const controller = new AbortController();
      request.current = controller;
      const { signal } = controller;
      const payload = { proof: proof.current, password: newPasswordSchema.parse(value.password) };
      try {
        const api = createWebBrowserApi();
        const { token } = await api.getCsrfContext({ signal });
        await (mode === "verify" ? api.verifyAccountEmail : api.resetAccountPassword)(payload, {
          csrfToken: token,
          signal,
        });
        if (!signal.aborted) {
          proof.current = null;
          const next = takeReturn(mode, locale);
          setContinueHref(`/${locale}/sign-in?${new URLSearchParams({ next })}`);
          setStatus("done");
        }
      } catch (error) {
        if (signal.aborted) return;
        if (error instanceof ApiClientError && error.problem?.code === "INVALID_PROOF") {
          proof.current = null;
          setStatus("invalid");
        } else setStatus("error");
      } finally {
        request.current = null;
      }
    },
  });
  if (status === "loading") return <p role="status">{messages.loading}</p>;
  if (status === "invalid")
    return (
      <div className="space-y-4">
        <div role="alert">
          <p ref={invalidMessage} tabIndex={-1}>
            {messages.invalid}
          </p>
        </div>
        <Link href={retry}>{messages.retry}</Link>
      </div>
    );
  if (status === "done")
    return (
      <div className="space-y-4">
        <p role="status">{mode === "verify" ? messages.verified : messages.saved}</p>
        <Link href={continueHref}>{messages.signIn}</Link>
      </div>
    );

  return (
    <form
      method="post"
      noValidate
      className="flex max-w-md flex-col gap-5"
      onSubmit={(event) => {
        event.preventDefault();
        if (!request.current) void form.handleSubmit();
      }}
    >
      <form.Subscribe selector={(state) => state.isSubmitting}>
        {(pending) => (
          <>
            <form.Field name="password" validators={{ onSubmit: newPasswordSchema }}>
              {(field) => {
                const invalid = field.state.meta.errors.length > 0;
                return (
                  <Field data-invalid={invalid || undefined}>
                    <FieldLabel htmlFor={id}>{messages.password}</FieldLabel>
                    <Input
                      ref={input}
                      id={id}
                      name={field.name}
                      type="password"
                      autoComplete="new-password"
                      required
                      readOnly={pending}
                      className="min-h-12"
                      value={field.state.value}
                      onBlur={field.handleBlur}
                      onChange={(event) => field.handleChange(event.target.value)}
                      aria-invalid={invalid}
                      aria-describedby={invalid ? `${id}-error` : undefined}
                    />
                    {invalid && (
                      <FieldError id={`${id}-error`}>{messages.invalidPassword}</FieldError>
                    )}
                  </Field>
                );
              }}
            </form.Field>
            {status === "error" && <p role="alert">{messages.error}</p>}
            <Button type="submit" disabled={pending} className="min-h-12 self-start">
              {pending ? messages.pending : mode === "verify" ? messages.confirm : messages.save}
            </Button>
          </>
        )}
      </form.Subscribe>
    </form>
  );
}
