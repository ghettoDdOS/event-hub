"use client";

import { ApiClientError } from "@eventhub/api-client";
import {
  bookingOrderInputSchema,
  displayNameSchema,
  emailAddressSchema,
} from "@eventhub/api-client/schemas";
import { Button, ButtonLink } from "@eventhub/ui/button";
import { Field, FieldError, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import { useForm } from "@tanstack/react-form";
import { Plus, Ticket, Trash2 } from "lucide-react";
import { useEffect, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import { loginHref } from "../../../shared/auth/return-context";
import type { Locale } from "../../../shared/i18n";
import type en from "../../../shared/i18n/messages/en.json";
import { bookingCommand } from "../model/command";

const blank = () => ({ name: "", email: "" });
const fields = ["name", "email"] as const;
const schemas = { name: displayNameSchema, email: emailAddressSchema };
const conflicts = {
  BOOKING_CLOSED: "closed",
  INSUFFICIENT_CAPACITY: "capacity",
  ATTENDEE_ALREADY_REGISTERED: "alreadyRegistered",
  COMMAND_IN_PROGRESS: "inProgress",
  ORDER_TOTAL_TOO_HIGH: "totalTooHigh",
} as const;
type Feedback =
  | (typeof conflicts)[keyof typeof conflicts]
  | "unavailable"
  | "invalidGroup"
  | "unverified"
  | "rateLimited";

export function BookingForm({
  eventId,
  locale,
  priceMinor,
  messages,
}: {
  eventId: string;
  locale: Locale;
  priceMinor: number;
  messages: typeof en.Booking;
}) {
  const [price, setPrice] = useState(priceMinor);
  const [quote, setQuote] = useState<number | null>(null);
  const [feedback, setFeedback] = useState<Feedback | null>(null);
  const [fieldErrors, setFieldErrors] = useState(new Set<string>());
  const attempt = useRef<ReturnType<typeof bookingCommand> | null>(null);
  const request = useRef<AbortController | null>(null);
  const panel = useRef<HTMLFormElement>(null);
  const alert = useRef<HTMLParagraphElement>(null);
  const refusal = useRef<HTMLParagraphElement>(null);
  const bookingPath = `/${locale}/events/${eventId}/booking`;
  const money = (minor: number) =>
    new Intl.NumberFormat(locale, { style: "currency", currency: "RUB" }).format(minor / 100);
  const focusInvalid = () =>
    panel.current?.querySelector<HTMLInputElement>("input[aria-invalid=true]")?.focus();
  useEffect(() => () => request.current?.abort(), []);
  useEffect(() => {
    if (feedback === "capacity") refusal.current?.focus();
  }, [feedback]);

  function clearFeedback() {
    setFieldErrors(new Set());
    setFeedback(null);
  }

  const form = useForm({
    defaultValues: { participants: [blank()] },
    onSubmitInvalid: () => requestAnimationFrame(focusInvalid),
    onSubmit: async ({ value }) => {
      if (request.current || quote !== null) return;
      const input = bookingOrderInputSchema.safeParse({
        ...value,
        eventId,
        locale,
        confirmedPriceMinor: price,
      });
      if (!input.success) {
        setFeedback("invalidGroup");
        return;
      }
      const controller = new AbortController();
      const { signal } = controller;
      request.current = controller;
      clearFeedback();
      try {
        const api = createWebBrowserApi();
        const { token } = await api.getCsrfContext({ signal });
        const command = bookingCommand(input.data, attempt.current);
        attempt.current = command;
        const result = await api.createBookingOrder(input.data, {
          csrfToken: token,
          idempotencyKey: command.key,
          signal,
        });
        if (!signal.aborted) window.location.replace(`/${locale}/orders/${result.orderId}`);
      } catch (error) {
        if (signal.aborted) return;
        if (error instanceof ApiClientError) {
          const code = error.problem?.code;
          if (code === "AUTHENTICATION_REQUIRED") {
            form.reset();
            window.location.replace(loginHref(locale, bookingPath));
            return;
          }
          if (code === "PRICE_CHANGED" && error.currentPrice) {
            attempt.current = null;
            setQuote(error.currentPrice.unitPriceMinor);
            requestAnimationFrame(() => alert.current?.focus());
            return;
          }
          if (code === "EMAIL_VERIFICATION_REQUIRED") setFeedback("unverified");
          else if (error.status === 422) {
            setFieldErrors(new Set(Object.keys(error.problem?.errors ?? {})));
            setFeedback(code === "ORDER_TOTAL_TOO_HIGH" ? "totalTooHigh" : "invalidGroup");
            requestAnimationFrame(focusInvalid);
          } else if (code && Object.hasOwn(conflicts, code))
            setFeedback(conflicts[code as keyof typeof conflicts]);
          else setFeedback(error.status === 429 ? "rateLimited" : "unavailable");
        } else setFeedback("unavailable");
      } finally {
        request.current = null;
      }
    },
  });

  return (
    <form
      ref={panel}
      method="post"
      noValidate
      aria-labelledby="content"
      className="mt-5 grid gap-5"
      onSubmit={(event) => {
        event.preventDefault();
        if (!form.state.isSubmitting && quote === null) void form.handleSubmit();
      }}
    >
      <p>
        {messages.unitPrice}: <strong>{money(price)}</strong>
      </p>
      <form.Subscribe selector={(state) => state.isSubmitting}>
        {(pending) => (
          <>
            <form.Field name="participants" mode="array">
              {(group) => (
                <>
                  {group.state.value.map((_, index) => (
                    <fieldset key={index} className="grid gap-3 border-t pt-3" disabled={pending}>
                      <legend className="pe-2 font-semibold">
                        {messages.participant} {index + 1}
                      </legend>
                      {fields.map((name) => {
                        const path = `participants[${index}].${name}` as const;
                        const id = `booking-${index}-${name}`;
                        return (
                          <form.Field
                            key={name}
                            name={path}
                            validators={{ onSubmit: schemas[name] }}
                          >
                            {(field) => {
                              const invalid =
                                field.state.meta.errors.length > 0 || fieldErrors.has(path);
                              return (
                                <Field data-invalid={invalid || undefined}>
                                  <FieldLabel htmlFor={id}>{messages[name]}</FieldLabel>
                                  <Input
                                    id={id}
                                    type={name === "email" ? "email" : "text"}
                                    name={path}
                                    required
                                    autoComplete="off"
                                    spellCheck={name === "name"}
                                    className="min-h-12 text-base md:text-base"
                                    aria-invalid={invalid || undefined}
                                    aria-describedby={invalid ? `${id}-error` : undefined}
                                    value={field.state.value}
                                    onBlur={field.handleBlur}
                                    onChange={(event) => {
                                      field.handleChange(event.target.value);
                                      clearFeedback();
                                    }}
                                  />
                                  {invalid && (
                                    <FieldError id={`${id}-error`}>
                                      {name === "name"
                                        ? messages.invalidName
                                        : messages.invalidEmail}
                                    </FieldError>
                                  )}
                                </Field>
                              );
                            }}
                          </form.Field>
                        );
                      })}
                      {group.state.value.length > 1 && (
                        <Button
                          type="button"
                          variant="ghost"
                          className="min-h-12 justify-self-start"
                          aria-label={`${messages.remove} ${index + 1}`}
                          onClick={() => {
                            void group.removeValue(index);
                            clearFeedback();
                          }}
                        >
                          <Trash2 aria-hidden="true" />
                          {messages.remove}
                        </Button>
                      )}
                    </fieldset>
                  ))}
                  {group.state.value.length < 3 && (
                    <Button
                      type="button"
                      variant="outline"
                      className="min-h-12 justify-self-start"
                      disabled={pending}
                      onClick={() => {
                        void group.pushValue(blank());
                        clearFeedback();
                      }}
                    >
                      <Plus aria-hidden="true" />
                      {messages.add}
                    </Button>
                  )}
                </>
              )}
            </form.Field>
            {feedback && (
              <div role="alert">
                <p ref={refusal} tabIndex={feedback === "capacity" ? -1 : undefined}>
                  {messages[feedback]}
                </p>
              </div>
            )}
            {feedback === "unverified" && (
              <ButtonLink href={loginHref(locale, bookingPath)} variant="outline">
                {messages.account}
              </ButtonLink>
            )}
            {quote !== null && (
              <div className="grid gap-2 border-t pt-4">
                <p ref={alert} role="alert" tabIndex={-1}>
                  {messages.changedPrice}: <strong>{money(quote)}</strong>
                  <form.Subscribe selector={(state) => state.values.participants.length}>
                    {(count) => (
                      <span className="block">
                        {messages.groupTotal}: <strong>{money(quote * count)}</strong>
                      </span>
                    )}
                  </form.Subscribe>
                </p>
                <Button
                  type="button"
                  variant="outline"
                  className="min-h-12 justify-self-start"
                  onClick={() => {
                    setPrice(quote);
                    setQuote(null);
                  }}
                >
                  {messages.acceptPrice}
                </Button>
              </div>
            )}
            <Button
              type="submit"
              className="min-h-12 justify-self-start"
              disabled={pending || quote !== null}
            >
              <Ticket aria-hidden="true" />
              {pending ? messages.pending : messages.submit}
            </Button>
          </>
        )}
      </form.Subscribe>
    </form>
  );
}
