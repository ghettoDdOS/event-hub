import { Button } from "@eventhub/ui/button";
import { Checkbox } from "@eventhub/ui/checkbox";
import {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@eventhub/ui/dialog";
import { Field, FieldError, FieldGroup, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import {
  Select,
  SelectContent,
  SelectGroup,
  SelectItem,
  SelectLabel,
  SelectTrigger,
  SelectValue,
} from "@eventhub/ui/select";
import { useForm } from "@tanstack/react-form";
import { CalendarDaysIcon, SearchIcon } from "lucide-react";
import { useEffect, useId, useRef, useState, type Ref } from "react";
import { z } from "zod";

import {
  calendarDate,
  type CatalogFilters as Criteria,
  type CatalogMessages,
  type FilterOption,
} from "../model/catalog";

import styles from "./signal.module.css";

const searchSchema = z.object({ q: z.string().trim().max(200) });
const rangeSchema = z
  .object({ fromDate: z.string(), toDate: z.string() })
  .refine(({ fromDate, toDate }) => !fromDate || !toDate || fromDate <= toDate, {
    path: ["toDate"],
  });

function SearchBox({
  messages,
  value,
  apply,
  inputRef,
}: {
  messages: CatalogMessages;
  value: string;
  apply: (value: string) => void;
  inputRef: Ref<HTMLInputElement>;
}) {
  const id = useId();
  const form = useForm({
    defaultValues: { q: value },
    validators: { onSubmit: searchSchema },
    onSubmit: ({ value }) => apply(searchSchema.parse(value).q),
  });
  useEffect(() => {
    form.reset({ q: value });
  }, [form, value]);
  return (
    <form
      onSubmit={(event) => {
        event.preventDefault();
        void form.handleSubmit();
      }}
    >
      <Field className={styles.field}>
        <FieldLabel htmlFor={id}>{messages.search}</FieldLabel>
        <div className={styles.searchInput}>
          <div className={styles.queryInput}>
            <SearchIcon aria-hidden="true" />
            <form.Field name="q">
              {(field) => (
                <Input
                  ref={inputRef}
                  id={id}
                  name={field.name}
                  className={styles.control}
                  type="search"
                  enterKeyHint="search"
                  maxLength={200}
                  placeholder={messages.placeholder}
                  value={field.state.value}
                  onChange={(event) => field.handleChange(event.target.value)}
                />
              )}
            </form.Field>
          </div>
          <Button className={styles.control} type="submit">
            {messages.find}
          </Button>
        </div>
      </Field>
    </form>
  );
}

function FilterSelect({
  label,
  all,
  value,
  options,
  apply,
}: {
  label: string;
  all: string;
  value: string;
  options: readonly FilterOption[];
  apply: (value: string) => void;
}) {
  const items = [{ value: "", label: all }, ...options];
  if (value && !items.some((item) => item.value === value)) items.push({ value, label });
  return (
    <Field className={styles.field}>
      <Select items={items} value={value} modal={false} onValueChange={(next) => apply(next ?? "")}>
        <SelectLabel>{label}</SelectLabel>
        <SelectTrigger className={styles.control}>
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          <SelectGroup>
            {items.map((item) => (
              <SelectItem key={item.value} value={item.value}>
                {item.label}
              </SelectItem>
            ))}
          </SelectGroup>
        </SelectContent>
      </Select>
    </Field>
  );
}

function DateRange({
  filters,
  messages,
  locale,
  apply,
}: {
  filters: Criteria;
  messages: CatalogMessages;
  locale: string;
  apply: (value: Pick<Criteria, "fromDate" | "toDate">) => void;
}) {
  const id = useId();
  const end = useRef<HTMLInputElement>(null);
  const [open, setOpen] = useState(false);
  const { fromDate, toDate } = filters;
  const form = useForm({
    defaultValues: { fromDate, toDate },
    validators: { onSubmit: rangeSchema },
    onSubmitInvalid: () => end.current?.focus(),
    onSubmit: ({ value }) => {
      apply(rangeSchema.parse(value));
      setOpen(false);
    },
  });
  const format = (day: string) =>
    calendarDate(day, locale, { day: "numeric", month: "short", year: "numeric" });
  const text =
    fromDate && toDate
      ? fromDate === toDate
        ? format(fromDate)
        : `${format(fromDate)} \u2013 ${format(toDate)}`
      : fromDate
        ? `${messages.from} ${format(fromDate)}`
        : toDate
          ? `${messages.to} ${format(toDate)}`
          : messages.anyDates;

  return (
    <Field className={styles.field}>
      <span id={`${id}-label`}>{messages.dates}</span>
      <Dialog
        open={open}
        onOpenChange={(next) => {
          if (next) form.reset({ fromDate, toDate });
          setOpen(next);
        }}
      >
        <DialogTrigger
          render={<Button variant="outline" className={styles.dateControl} />}
          aria-labelledby={`${id}-label ${id}-value`}
        >
          <CalendarDaysIcon data-icon="inline-start" aria-hidden="true" />
          <span id={`${id}-value`}>{text}</span>
        </DialogTrigger>
        <DialogContent showCloseButton={false}>
          <DialogHeader>
            <DialogTitle>{messages.dateRange}</DialogTitle>
            <DialogDescription>{messages.dateHint}</DialogDescription>
          </DialogHeader>
          <form
            className={styles.dateForm}
            onSubmit={(event) => {
              event.preventDefault();
              void form.handleSubmit();
            }}
          >
            <FieldGroup className={styles.dateForm}>
              {(["fromDate", "toDate"] as const).map((name) => (
                <form.Field key={name} name={name}>
                  {(field) => {
                    const invalid = field.state.meta.errors.length > 0;
                    return (
                      <Field className={styles.field} data-invalid={invalid || undefined}>
                        <FieldLabel htmlFor={`${id}-${name}`}>
                          {name === "fromDate" ? messages.from : messages.to}
                        </FieldLabel>
                        <Input
                          id={`${id}-${name}`}
                          name={name}
                          ref={name === "toDate" ? end : undefined}
                          className={styles.control}
                          type="date"
                          aria-invalid={invalid || undefined}
                          aria-describedby={invalid ? `${id}-error` : undefined}
                          value={field.state.value}
                          onChange={(event) => field.handleChange(event.target.value)}
                        />
                        {invalid && (
                          <FieldError id={`${id}-error`}>{messages.invalidDates}</FieldError>
                        )}
                      </Field>
                    );
                  }}
                </form.Field>
              ))}
            </FieldGroup>
            <div className={styles.dialogActions}>
              <DialogClose render={<Button variant="outline" className={styles.control} />}>
                {messages.cancel}
              </DialogClose>
              <Button type="submit" className={styles.control}>
                {messages.applyDates}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </Field>
  );
}

export function CatalogFilters({
  messages,
  locale,
  filters,
  cities,
  topics,
  apply,
  searchRef,
}: {
  messages: CatalogMessages;
  locale: string;
  filters: Criteria;
  cities: readonly FilterOption[];
  topics: readonly FilterOption[];
  apply: (value: Criteria) => void;
  searchRef: Ref<HTMLInputElement>;
}) {
  const seats = useId();
  const patch = (value: Partial<Criteria>) => apply({ ...filters, ...value });
  return (
    <search aria-label={messages.search} className={styles.filters}>
      <FieldGroup className={styles.filterGrid}>
        <SearchBox
          messages={messages}
          value={filters.q}
          apply={(q) => patch({ q })}
          inputRef={searchRef}
        />
        <FilterSelect
          label={messages.city}
          all={messages.allCities}
          value={filters.cityId}
          options={cities}
          apply={(cityId) => patch({ cityId })}
        />
        <FilterSelect
          label={messages.topic}
          all={messages.allTopics}
          value={filters.topicId}
          options={topics}
          apply={(topicId) => patch({ topicId })}
        />
        <DateRange messages={messages} locale={locale} filters={filters} apply={patch} />
      </FieldGroup>
      <Field className={styles.seats} orientation="horizontal">
        <Checkbox
          id={seats}
          checked={filters.onlyAvailable}
          onCheckedChange={(onlyAvailable) => patch({ onlyAvailable })}
        />
        <FieldLabel htmlFor={seats}>{messages.onlyAvailable}</FieldLabel>
      </Field>
    </search>
  );
}
