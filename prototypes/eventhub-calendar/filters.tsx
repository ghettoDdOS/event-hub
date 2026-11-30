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
import { CalendarDaysIcon, SearchIcon } from "lucide-react";
import { useRef, useState, type FormEvent } from "react";

import { copy } from "./copy.mjs";
import { cities, dateOptions, formatDate, topics, type readFilters } from "./model.mjs";

type Language = keyof typeof copy;
type Filters = ReturnType<typeof readFilters>;
type Patch = (values: Partial<Filters>) => void;
type Option = { value: string; label: string };

function Picker({
  label,
  options,
  value,
  onChange,
  invalid,
  triggerRef,
}: {
  label: string;
  options: Option[];
  value: string;
  onChange: (value: string) => void;
  invalid?: boolean;
  triggerRef?: React.Ref<HTMLButtonElement>;
}) {
  return (
    <Field className="picker-field" data-invalid={invalid || undefined}>
      <Select
        items={options}
        value={value}
        modal={false}
        onValueChange={(next) => onChange(next ?? "")}
      >
        <SelectLabel className="control-label">{label}</SelectLabel>
        <SelectTrigger
          ref={triggerRef}
          aria-invalid={invalid || undefined}
          aria-describedby={invalid ? "range-error" : undefined}
        >
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          <SelectGroup>
            {options.map((item) => (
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

function Dates({ lang, filters, patch }: { lang: Language; filters: Filters; patch: Patch }) {
  const t = copy[lang];
  const [open, setOpen] = useState(false);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [invalid, setInvalid] = useState(false);
  const toTrigger = useRef<HTMLButtonElement>(null);
  const format = (date: string) => formatDate(date, lang, { day: "numeric", month: "short" });
  const dates = [
    { value: "", label: t.noLimit },
    ...dateOptions.map((value) => ({ value, label: format(value) })),
  ];
  const rangeLabel =
    filters.from && filters.to
      ? filters.from === filters.to
        ? format(filters.from)
        : `${format(filters.from)} \u2013 ${format(filters.to)}`
      : filters.from
        ? `${t.from} ${format(filters.from)}`
        : filters.to
          ? `${t.to} ${format(filters.to)}`
          : t.anyDates;

  function apply(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (from && to && from > to) {
      setInvalid(true);
      toTrigger.current?.focus();
      return;
    }
    patch({ from, to });
    setOpen(false);
  }

  return (
    <Field className="date-field">
      <span className="control-label" id="dates-label">
        {t.dates}
      </span>
      <Dialog
        open={open}
        onOpenChange={(next) => {
          if (next) {
            setFrom(filters.from);
            setTo(filters.to);
            setInvalid(false);
          }
          setOpen(next);
        }}
      >
        <DialogTrigger
          render={<Button variant="outline" className="date-trigger" />}
          aria-labelledby="dates-label dates-current"
          data-filtered={Boolean(filters.from || filters.to) || undefined}
        >
          <CalendarDaysIcon data-icon="inline-start" aria-hidden="true" />
          <span id="dates-current">{rangeLabel}</span>
        </DialogTrigger>
        <DialogContent className="date-dialog" showCloseButton={false}>
          <DialogHeader>
            <DialogTitle>{t.dateRange}</DialogTitle>
            <DialogDescription>{t.datesHint}</DialogDescription>
          </DialogHeader>
          <form className="range-form" onSubmit={apply}>
            <FieldGroup className="range-grid">
              <Picker
                label={t.from}
                options={dates}
                value={from}
                onChange={(value) => {
                  setFrom(value);
                  setInvalid(false);
                }}
              />
              <Picker
                label={t.to}
                options={dates}
                value={to}
                triggerRef={toTrigger}
                invalid={invalid}
                onChange={(value) => {
                  setTo(value);
                  setInvalid(false);
                }}
              />
            </FieldGroup>
            {invalid && <FieldError id="range-error">{t.invalidRange}</FieldError>}
            <div className="dialog-actions">
              <DialogClose render={<Button type="button" variant="outline" />}>
                {t.cancel}
              </DialogClose>
              <Button type="submit">{t.apply}</Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </Field>
  );
}

export function FilterBar({
  lang,
  path,
  filters,
  patch,
  searchRef,
}: {
  lang: Language;
  path: string;
  filters: Filters;
  patch: Patch;
  searchRef: React.Ref<HTMLInputElement>;
}) {
  const t = copy[lang];
  const i = lang === "ru" ? 0 : 1;
  const [query, setQuery] = useState({ applied: filters.q, value: filters.q });
  const toOptions = (all: string, entries: Record<string, string[]>) => [
    { value: "", label: all },
    ...Object.entries(entries).map(([value, labels]) => ({ value, label: labels[i] })),
  ];

  if (query.applied !== filters.q) {
    setQuery({ applied: filters.q, value: filters.q });
  }

  return (
    <search className="filters" aria-label={t.search}>
      <FieldGroup className="filter-grid">
        <form
          action={path}
          method="get"
          className="query-form"
          onSubmit={(event) => {
            event.preventDefault();
            const value = new FormData(event.currentTarget).get("q")?.toString().trim() || "";
            patch({ q: value });
            setQuery({ applied: value, value });
          }}
        >
          {lang === "en" && <input type="hidden" name="lang" value="en" />}
          {filters.font && <input type="hidden" name="font" value={filters.font} />}
          {(["city", "topic", "from", "to", "seats"] as const).map(
            (key) =>
              filters[key] && <input key={key} type="hidden" name={key} value={filters[key]} />,
          )}
          <Field>
            <FieldLabel className="control-label" htmlFor="query">
              {t.search}
            </FieldLabel>
            <div className="query-input">
              <SearchIcon aria-hidden="true" />
              <Input
                id="query"
                ref={searchRef}
                name="q"
                type="search"
                placeholder={t.placeholder}
                value={query.value}
                onChange={(event) => setQuery({ applied: filters.q, value: event.target.value })}
                maxLength={120}
                autoComplete="off"
                enterKeyHint="search"
              />
              <Button type="submit">{t.find}</Button>
            </div>
          </Field>
        </form>
        <Picker
          label={t.city}
          options={toOptions(t.allCities, cities)}
          value={filters.city ?? ""}
          onChange={(city) => patch({ city })}
        />
        <Picker
          label={t.topic}
          options={toOptions(t.allTopics, topics)}
          value={filters.topic ?? ""}
          onChange={(topic) => patch({ topic })}
        />
        <Dates lang={lang} filters={filters} patch={patch} />
      </FieldGroup>
      <Field orientation="horizontal" className="seats-field">
        <Checkbox
          id="seats"
          checked={Boolean(filters.seats)}
          onCheckedChange={(checked) => patch({ seats: checked ? "1" : "" })}
        />
        <FieldLabel htmlFor="seats">{t.seats}</FieldLabel>
      </Field>
    </search>
  );
}
