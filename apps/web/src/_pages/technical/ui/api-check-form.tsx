"use client";

import type { EventHubClient } from "@eventhub/api-client";
import { Button } from "@eventhub/ui/button";
import { Field, FieldDescription, FieldError, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import { useForm } from "@tanstack/react-form";
import { Activity } from "lucide-react";
import { useEffect, useId, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import type en from "../../../shared/i18n/messages/en.json";
import { checkSchema, mapCheckError, runApiCheck, type CheckFeedback } from "../model/api-check";

export function ApiCheckForm({
  messages,
  client,
}: {
  messages: typeof en.Check;
  client?: EventHubClient;
}) {
  const id = useId();
  const input = useRef<HTMLInputElement>(null);
  const request = useRef<AbortController | null>(null);
  const [feedback, setFeedback] = useState<CheckFeedback | null>(null);
  const [complete, setComplete] = useState(false);
  useEffect(() => () => request.current?.abort(), []);

  const form = useForm({
    defaultValues: { requestId: "" },
    validators: { onSubmit: checkSchema },
    onSubmitInvalid: () => input.current?.focus(),
    onSubmit: async ({ value }) => {
      const controller = new AbortController();
      request.current = controller;
      setFeedback(null);
      setComplete(false);
      try {
        const payload = checkSchema.parse(value);
        await runApiCheck(client ?? createWebBrowserApi(), payload, controller.signal);
        if (!controller.signal.aborted) setComplete(true);
      } catch (error) {
        if (!controller.signal.aborted) {
          const mapped = mapCheckError(error);
          setFeedback(mapped);
          if (mapped.field) input.current?.focus();
        }
      } finally {
        if (request.current === controller) request.current = null;
      }
    },
  });

  return (
    <form
      aria-labelledby={`${id}-title`}
      noValidate
      className="mt-8 flex max-w-md flex-col gap-5"
      onSubmit={(event) => {
        event.preventDefault();
        if (!form.state.isSubmitting) void form.handleSubmit();
      }}
    >
      <h2 id={`${id}-title`} className="text-lg font-semibold">
        {messages.title}
      </h2>
      <form.Subscribe selector={(state) => state.isSubmitting}>
        {(pending) => (
          <>
            <form.Field name="requestId">
              {(field) => {
                const invalid = field.state.meta.errors.length > 0 || Boolean(feedback?.field);
                return (
                  <Field data-invalid={invalid || undefined}>
                    <FieldLabel htmlFor={`${id}-requestId`}>{messages.requestId}</FieldLabel>
                    <FieldDescription id={`${id}-hint`}>{messages.format}</FieldDescription>
                    <Input
                      ref={input}
                      id={`${id}-requestId`}
                      name={field.name}
                      required
                      readOnly={pending}
                      maxLength={132}
                      autoComplete="off"
                      autoCapitalize="none"
                      autoCorrect="off"
                      spellCheck={false}
                      className="min-h-12 text-base md:text-base"
                      aria-invalid={invalid}
                      aria-describedby={`${id}-hint${invalid ? ` ${id}-error` : ""}`}
                      value={field.state.value}
                      onBlur={field.handleBlur}
                      onChange={(event) => {
                        field.handleChange(event.target.value);
                        setFeedback(null);
                        setComplete(false);
                      }}
                    />
                    {invalid && <FieldError id={`${id}-error`}>{messages.invalidId}</FieldError>}
                  </Field>
                );
              }}
            </form.Field>
            {feedback && <p role="alert">{messages[feedback.form]}</p>}
            <Button type="submit" disabled={pending} className="min-h-12 min-w-48 self-start">
              <Activity aria-hidden="true" data-icon="inline-start" />
              {pending ? messages.pending : messages.submit}
            </Button>
          </>
        )}
      </form.Subscribe>
      <p role="status" className="min-h-6">
        {complete ? messages.success : ""}
      </p>
    </form>
  );
}
