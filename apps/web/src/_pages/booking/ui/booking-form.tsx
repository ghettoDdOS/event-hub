"use client";

import { ApiClientError, type EventHubClient } from "@eventhub/api-client";
import {
  bookingOrderInputSchema,
  displayNameSchema,
  emailAddressSchema,
} from "@eventhub/api-client/schemas";
import type { BookingOrderInput, IdentitySession } from "@eventhub/api-client/types";
import { Button, ButtonLink } from "@eventhub/ui/button";
import { Field, FieldLabel, FieldError } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import { useForm } from "@tanstack/react-form";
import { PlusIcon, Trash2Icon } from "lucide-react";
import { useEffect, useId, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import type { Locale } from "../../../shared/i18n";
import type en from "../../../shared/i18n/messages/en.json";
import { createBookingAttempt } from "../model/attempt";

type BookingClient = Pick<
  EventHubClient,
  "getIdentitySession" | "getCsrfContext" | "createBookingOrder"
>;
type Failure =
  | "capacity"
  | "closed"
  | "duplicate"
  | "unknown"
  | "error"
  | "expiredSession"
  | "verify";
function money(value: number, locale: Locale, free: string) {
  return value === 0
    ? free
    : new Intl.NumberFormat(locale, { style: "currency", currency: "RUB" }).format(value / 100);
}
function continueTo(href: string) {
  window.location.replace(href);
}

export function BookingForm({
  eventId,
  mode,
  locale,
  priceMinor,
  messages: t,
  client,
  onSuccess = continueTo,
}: {
  eventId: string;
  mode: "self" | "group";
  locale: Locale;
  priceMinor: number;
  messages: typeof en.Booking;
  client?: BookingClient;
  onSuccess?: (href: string) => void;
}) {
  const [profile, setProfile] = useState<Pick<IdentitySession, "account" | "email"> | null>(null);
  const [profileError, setProfileError] = useState(false);
  const [price, setPrice] = useState(priceMinor);
  const [newPrice, setNewPrice] = useState<number | null>(null);
  const [failure, setFailure] = useState<Failure | null>(null);
  const [serverFields, setServerFields] = useState<string[]>([]);
  const request = useRef<AbortController | null>(null);
  const attempt = useRef<ReturnType<typeof createBookingAttempt> | null>(null);
  const element = useRef<HTMLFormElement>(null);
  const id = useId();
  const destination = `/${locale}/events/${eventId}/book/${mode}`;
  const capacityMessage = useRef<HTMLParagraphElement>(null);
  useEffect(() => {
    if (failure === "capacity") capacityMessage.current?.focus();
  }, [failure]);
  useEffect(() => {
    const controller = new AbortController();
    if (mode === "self") {
      const api = client ?? createWebBrowserApi();
      void api.getIdentitySession({ signal: controller.signal }).then(
        ({ account, email }) => {
          if (!controller.signal.aborted) setProfile({ account, email });
        },
        () => {
          if (!controller.signal.aborted) setProfileError(true);
        },
      );
    }
    return () => {
      controller.abort();
      request.current?.abort();
    };
  }, [client, mode]);

  const form = useForm({
    defaultValues: { participants: [{ name: "", email: "" }] },
    onSubmitInvalid: () =>
      element.current?.querySelector<HTMLInputElement>('[aria-invalid="true"]')?.focus(),
    onSubmit: async ({ value }) => {
      if (request.current || newPrice !== null) return;
      const controller = new AbortController();
      const { signal } = controller;
      request.current = controller;
      setFailure(null);
      setServerFields([]);
      try {
        const api = client ?? createWebBrowserApi();
        let participants: BookingOrderInput["participants"] = value.participants;
        if (mode === "self") {
          const current = await api.getIdentitySession({ signal });
          if (!current.account.emailVerified) {
            setFailure("verify");
            return;
          }
          participants = [{ name: current.account.name, email: current.email }];
          if (!signal.aborted) setProfile({ account: current.account, email: current.email });
        }
        const input = bookingOrderInputSchema.parse({
          eventId,
          locale,
          confirmedPriceMinor: price,
          participants,
        });
        attempt.current ??= createBookingAttempt();
        const command = attempt.current.prepare(input);
        const { token } = await api.getCsrfContext({ signal });
        const result = await api.createBookingOrder(command.input, {
          csrfToken: token,
          idempotencyKey: command.idempotencyKey,
          signal,
        });
        if (!signal.aborted) onSuccess(`/${locale}/orders/${result.orderId}`);
      } catch (error) {
        if (signal.aborted) return;
        if (error instanceof ApiClientError) {
          if (mode === "group" && error.problem?.code === "VALIDATION_FAILED") {
            const fields = value.participants.flatMap((_, index) =>
              (["name", "email"] as const)
                .map((name) => `participants[${index}].${name}`)
                .filter((name) => Object.hasOwn(error.problem?.errors ?? {}, name)),
            );
            setServerFields(fields);
            if (fields[0])
              element.current?.querySelector<HTMLInputElement>(`[name="${fields[0]}"]`)?.focus();
          }
          if (error.problem?.code === "PRICE_CHANGED" && error.currentPrice) {
            setNewPrice(error.currentPrice.unitPriceMinor);
          } else {
            const code = error.problem?.code;
            setFailure(
              error.status === 401
                ? "expiredSession"
                : code === "EMAIL_VERIFICATION_REQUIRED"
                  ? "verify"
                  : code === "INSUFFICIENT_CAPACITY"
                    ? "capacity"
                    : code === "BOOKING_CLOSED"
                      ? "closed"
                      : code === "ATTENDEE_ALREADY_REGISTERED" || code === "DUPLICATE_ATTENDEE"
                        ? "duplicate"
                        : error.kind === "network" ||
                            error.kind === "schema" ||
                            code === "COMMAND_IN_PROGRESS" ||
                            (error.status ?? 0) >= 500
                          ? "unknown"
                          : "error",
            );
          }
        } else setFailure("error");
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
      onSubmit={(event) => {
        event.preventDefault();
        if (!request.current) void form.handleSubmit();
      }}
      className="space-y-6"
    >
      <form.Subscribe
        selector={(state) => ({
          pending: state.isSubmitting,
          count: state.values.participants.length,
        })}
      >
        {({ pending, count }) => (
          <>
            {mode === "self" ? (
              profile ? (
                <section aria-label={t.profile} className="border-y py-5">
                  <p className="font-semibold">{profile.account.name}</p>
                  <p className="break-all text-muted-foreground">{profile.email}</p>
                </section>
              ) : (
                <p role={profileError ? "alert" : "status"}>
                  {profileError ? t.profileError : t.profileLoading}
                </p>
              )
            ) : (
              <form.Field name="participants" mode="array">
                {(participants) => (
                  <div className="space-y-6">
                    {participants.state.value.map((_, index) => (
                      <fieldset key={index} className="min-w-0 space-y-4 border-t pt-4">
                        <legend className="px-1 font-semibold">
                          {t.participant} {index + 1}
                        </legend>
                        {(["name", "email"] as const).map((name) => (
                          <form.Field
                            key={name}
                            name={`participants[${index}].${name}`}
                            validators={{
                              onSubmit: name === "name" ? displayNameSchema : emailAddressSchema,
                            }}
                          >
                            {(field) => {
                              const invalid =
                                field.state.meta.errors.length > 0 ||
                                serverFields.includes(field.name);
                              const inputId = `${id}-${index}-${name}`;
                              return (
                                <Field data-invalid={invalid || undefined}>
                                  <FieldLabel htmlFor={inputId}>
                                    {t[name]} {index + 1}
                                  </FieldLabel>
                                  <Input
                                    id={inputId}
                                    name={field.name}
                                    type={name === "email" ? "email" : "text"}
                                    autoComplete={`section-participant-${index} ${name}`}
                                    required
                                    readOnly={pending}
                                    className="min-h-12 text-base"
                                    value={field.state.value}
                                    onBlur={field.handleBlur}
                                    onChange={(event) => {
                                      field.handleChange(event.target.value);
                                      setServerFields((previous) =>
                                        previous.filter((name) => name !== field.name),
                                      );
                                    }}
                                    aria-invalid={invalid}
                                    aria-describedby={invalid ? `${inputId}-error` : undefined}
                                  />
                                  {invalid && (
                                    <FieldError id={`${inputId}-error`}>
                                      {t[`${name}Error`]}
                                    </FieldError>
                                  )}
                                </Field>
                              );
                            }}
                          </form.Field>
                        ))}
                        {count > 1 && (
                          <Button
                            type="button"
                            variant="ghost"
                            disabled={pending}
                            aria-label={`${t.remove} ${index + 1}`}
                            title={`${t.remove} ${index + 1}`}
                            className="min-h-12 min-w-12"
                            onClick={() => {
                              setServerFields([]);
                              participants.removeValue(index);
                            }}
                          >
                            <Trash2Icon aria-hidden="true" />
                          </Button>
                        )}
                      </fieldset>
                    ))}
                    <Button
                      type="button"
                      variant="outline"
                      className="min-h-12"
                      disabled={pending || count >= 3}
                      onClick={() => participants.pushValue({ name: "", email: "" })}
                    >
                      <PlusIcon aria-hidden="true" />
                      {t.add}
                    </Button>
                  </div>
                )}
              </form.Field>
            )}
            <div className="space-y-4 border-t pt-5">
              <div className="flex flex-wrap items-baseline justify-between gap-3">
                <span>{t.total}</span>
                <strong className="text-2xl">
                  {money((newPrice ?? price) * (mode === "self" ? 1 : count), locale, t.free)}
                </strong>
              </div>
              {newPrice !== null && (
                <div className="space-y-3">
                  <p role="alert">{t.priceChanged}</p>
                  <Button
                    type="button"
                    variant="outline"
                    className="min-h-12"
                    onClick={() => {
                      setPrice(newPrice);
                      setNewPrice(null);
                    }}
                  >
                    {t.acceptPrice}
                  </Button>
                </div>
              )}
              {failure === "capacity" ? (
                <div role="alert">
                  <p ref={capacityMessage} tabIndex={-1}>
                    {t.capacity}
                  </p>
                </div>
              ) : (
                failure && <p role="alert">{t[failure]}</p>
              )}
              {failure === "expiredSession" ? (
                <ButtonLink
                  className="min-h-12"
                  href={`/${locale}/sign-in?${new URLSearchParams({ next: destination })}`}
                >
                  {t.signIn}
                </ButtonLink>
              ) : (
                <Button
                  type="submit"
                  className="min-h-12 w-full whitespace-normal"
                  disabled={pending || newPrice !== null || (mode === "self" && !profile)}
                >
                  {pending ? t.pending : price === 0 ? t.confirm : t.submit}
                </Button>
              )}
            </div>
          </>
        )}
      </form.Subscribe>
    </form>
  );
}
