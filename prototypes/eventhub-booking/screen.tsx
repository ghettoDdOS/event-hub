import { Button } from "@eventhub/ui/button";
import { Field, FieldError, FieldLabel } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";
import {
  ArrowLeft,
  ArrowRight,
  CalendarDays,
  Check,
  CircleAlert,
  Clock3,
  CreditCard,
  Mail,
  MapPin,
  Plus,
  Ticket,
  UserRound,
  X,
} from "lucide-react";
import { useEffect, useRef, useState, type FormEvent, type ReactNode } from "react";
import { createRoot } from "react-dom/client";

import "@eventhub/ui/styles.css";
import "./screen.css";

const titles = {
  event: ["LLM в продакшене", "LLMs in production"],
  login: ["Вход", "Sign in"],
  register: ["Регистрация", "Create an account"],
  mail: ["Проверьте почту", "Check your inbox"],
  verify: ["Подтвердите почту", "Confirm your email"],
  verified: ["Почта подтверждена", "Email confirmed"],
  forgot: ["Восстановление пароля", "Reset your password"],
  reset: ["Новый пароль", "New password"],
  self: ["Запись на событие", "Book your place"],
  booking: ["Запись группы", "Book your group"],
  order: ["Заказ EH-0412", "Order EH-0412"],
  gateway: ["Тестовая оплата", "Test payment"],
};
type Screen = keyof typeof titles;
type Scenario =
  | "normal"
  | "price"
  | "capacity"
  | "network"
  | "auth"
  | "link"
  | "free"
  | "expired"
  | "declined"
  | "private";
const scenarios: Record<Scenario, string[]> = {
  normal: ["Обычный ход", "Standard"],
  price: ["Новая цена", "Price change"],
  capacity: ["Нет мест для группы", "Not enough places"],
  network: ["Ответ потерян", "Response lost"],
  auth: ["Ошибка входа", "Sign-in error"],
  link: ["Ссылка истекла", "Expired link"],
  free: ["Бесплатная запись", "Free booking"],
  expired: ["Бронь истекла", "Expired reservation"],
  declined: ["Оплата отклонена", "Payment declined"],
  private: ["Чужой заказ", "Unavailable order"],
};
const initial = new URLSearchParams(location.search);
const entry = initial.get("screen");
const slot = initial.get("scenario");
const orderStates = ["preparing", "ready", "waiting", "success"];
const samplePeople = [
  { id: 1, name: "Anna Volkova", email: "anna@example.com" },
  { id: 2, name: "Max Kim", email: "max@example.com" },
];
let nextId = 3;

function App() {
  const [lang, setLang] = useState(initial.get("lang") === "en" ? 1 : 0);
  const [screen, setScreen] = useState<Screen>(
    entry && Object.hasOwn(titles, entry) ? (entry as Screen) : "login",
  );
  const [scenario, setScenario] = useState<Scenario>(
    slot && Object.hasOwn(scenarios, slot) ? (slot as Scenario) : "normal",
  );
  const [compact, setCompact] = useState(initial.get("layout") === "compact");
  const [signed, setSigned] = useState(
    entry === "self" || entry === "booking" || entry === "order" || entry === "gateway",
  );
  const [orderCount, setOrderCount] = useState(initial.has("sample") ? 2 : 1);
  const [mailKind, setMailKind] = useState<"verify" | "reset">("verify");
  const [email, setEmail] = useState("");
  const [profileName, setProfileName] = useState("Anna Volkova");
  const [people, setPeople] = useState(() =>
    initial.has("sample") ? samplePeople : [{ id: 1, name: "", email: "" }],
  );
  const [pending, setPending] = useState(false);
  const [issue, setIssue] = useState("");
  const [invalidPerson, setInvalidPerson] = useState<number>();
  const [repriced, setRepriced] = useState(false);
  const [order, setOrder] = useState(() =>
    Math.max(0, orderStates.indexOf(initial.get("status") ?? "preparing")),
  );
  const [resume, setResume] = useState<"event" | "order">("event");
  const [timer, setTimer] = useState<number | undefined>(undefined);
  const heading = useRef<HTMLHeadingElement>(null);
  const first = useRef(true);
  const t = (ru: string, en: string) => (lang ? en : ru);
  const price = scenario === "free" ? 0 : repriced || issue === "price" ? 3200 : 2800;
  const money = (sum: number) =>
    new Intl.NumberFormat(t("ru-RU", "en-GB"), {
      style: "currency",
      currency: "RUB",
      maximumFractionDigits: 0,
    }).format(sum);
  const go = (target: Screen) => {
    window.clearTimeout(timer);
    setPending(false);
    setIssue("");
    setInvalidPerson(undefined);
    setScreen(target);
  };
  useEffect(() => {
    document.documentElement.lang = lang ? "en" : "ru";
    const url = new URL(location.href);
    for (const [key, value] of Object.entries({
      screen,
      scenario,
      lang: lang ? "en" : "ru",
      layout: compact ? "compact" : "rail",
      status: orderStates[order],
    }))
      url.searchParams.set(key, value);
    history.replaceState(null, "", url);
    document.title = `${titles[screen][lang]} | EventHub`;
  }, [screen, scenario, lang, compact, order]);
  useEffect(() => {
    if (!first.current) heading.current?.focus();
    first.current = false;
  }, [screen]);
  useEffect(() => () => window.clearTimeout(timer), [timer]);

  const wait = (action: () => void) => {
    if (pending) return;
    setPending(true);
    setTimer(
      window.setTimeout(() => {
        setPending(false);
        action();
      }, 670),
    );
  };
  const action = (label: string, onClick: () => void, icon?: ReactNode, secondary = false) => (
    <Button className={secondary ? "secondary" : "primary"} disabled={pending} onClick={onClick}>
      {icon}
      {label}
    </Button>
  );
  const submit = (label: string) => (
    <Button className="primary" type="submit" disabled={pending}>
      {pending ? t("Подождите…", "Please wait…") : label}
      <ArrowRight />
    </Button>
  );
  const form = (handler: (data: FormData) => void, children: ReactNode) => (
    <form
      aria-busy={pending}
      onSubmit={(event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        wait(() => handler(data));
      }}
    >
      {children}
    </form>
  );
  const field = (
    name: string,
    label: string,
    type = "text",
    autocomplete = "off",
    initialValue = "",
  ) => (
    <Field>
      <FieldLabel htmlFor={name}>{label}</FieldLabel>
      <Input
        id={name}
        name={name}
        required
        type={type}
        autoComplete={autocomplete}
        defaultValue={initialValue}
        minLength={autocomplete === "new-password" ? 8 : undefined}
      />
    </Field>
  );
  const notice = (title: string, detail?: string, tone = "info") => (
    <div className={`notice ${tone}`} role={tone === "error" ? "alert" : "status"}>
      {tone === "success" ? <Check /> : tone === "error" ? <CircleAlert /> : <Clock3 />}
      <div>
        <strong>{title}</strong>
        {detail && <p>{detail}</p>}
      </div>
    </div>
  );
  const count = screen === "self" ? 1 : people.length;
  const total = (sum: number, quantity = count) => (
    <div className="total">
      <span>
        {t("Итого", "Total")}
        {(screen === "booking" || screen === "self") && (
          <small>
            {quantity} × {money(price)}
          </small>
        )}
      </span>
      <strong>{money(sum)}</strong>
    </div>
  );
  const eventContext = (
    <>
      <div className="receipt-kind">
        <Ticket />
        {t("Митап", "Meetup")}
      </div>
      <h2>{titles.event[lang]}</h2>
      <dl className="event-facts">
        <div>
          <dt>
            <CalendarDays />
            {t("Дата и время", "Date and time")}
          </dt>
          <dd>
            {t("12 декабря 2026, 11:00", "12 December 2026, 11:00")} <small>UTC+3</small>
          </dd>
        </div>
        <div>
          <dt>
            <MapPin />
            {t("Площадка", "Venue")}
          </dt>
          <dd>{t("Москва, Лекторий", "Moscow, Lecture Hall")}</dd>
        </div>
      </dl>
    </>
  );
  const stage =
    screen === "order" || screen === "gateway"
      ? 2
      : screen === "self" || screen === "booking"
        ? 1
        : 0;
  const statement = (
    <aside className="receipt" aria-label={t("Данные события", "Event details")}>
      {eventContext}
      {(screen === "booking" || screen === "self") && total(price * count)}
      {screen === "order" && total(price * orderCount)}
    </aside>
  );
  const emailLabel = t("Электронная почта", "Email address");
  const loginLabel = t("Войти", "Sign in");
  const back = t("К событию", "Back to event");
  const setPerson = (id: number, key: "name" | "email", value: string) =>
    setPeople((current) =>
      current.map((person) => (person.id === id ? { ...person, [key]: value } : person)),
    );
  const book = () => {
    const duplicate =
      screen === "booking" &&
      people.find((person, index) =>
        people
          .slice(0, index)
          .some((other) => other.email.trim().toLowerCase() === person.email.trim().toLowerCase()),
      );
    if (duplicate) {
      setInvalidPerson(duplicate.id);
      requestAnimationFrame(() => document.getElementById(`email-${duplicate.id}`)?.focus());
      return;
    }
    if (scenario === "price" && !repriced) {
      if (issue !== "price") {
        setIssue("price");
        return;
      }
      setRepriced(true);
    }
    if (scenario === "capacity" && count > 1) {
      setIssue("capacity");
      return;
    }
    if (scenario === "network" && issue !== "network") {
      setIssue("network");
      return;
    }
    setOrder(scenario === "free" ? 3 : 0);
    setOrderCount(count);
    go("order");
  };
  let content: ReactNode;
  switch (screen) {
    case "event":
      content = (
        <>
          <p>
            {t(
              "Выбор модели, проверка ответов и мониторинг после запуска.",
              "Model choice, evaluation and monitoring after launch.",
            )}
          </p>
          <div className="actions">
            {action(
              t("Записаться самому", "Book for myself"),
              () => {
                setResume("event");
                go(signed ? "self" : "login");
              },
              <ArrowRight />,
            )}
            {action(
              t("Записать группу", "Book for a group"),
              () => {
                setResume("event");
                go(signed ? "booking" : "login");
              },
              null,
              true,
            )}
          </div>
        </>
      );
      break;
    case "login":
      content = (
        <>
          <p>
            {resume === "order"
              ? t("Войдите, чтобы вернуться к заказу.", "Sign in to return to your order.")
              : t(
                  "Войдите, чтобы продолжить запись. Места пока не зарезервированы.",
                  "Sign in to continue. No places have been reserved yet.",
                )}
          </p>
          {issue &&
            notice(
              t("Не удалось войти", "Could not sign in"),
              t("Проверьте почту и пароль.", "Check your email and password."),
              "error",
            )}
          {form(
            (data) => {
              setEmail(String(data.get("email")));
              if (scenario === "auth") return setIssue("auth");
              setSigned(true);
              go(resume);
            },
            <>
              {field("email", emailLabel, "email", "username", email)}
              {field("password", t("Пароль", "Password"), "password", "current-password")}
              {submit(loginLabel)}
            </>,
          )}
          <div className="links">
            {action(t("Создать аккаунт", "Create an account"), () => go("register"), null, true)}
            {action(t("Забыли пароль?", "Forgot password?"), () => go("forgot"), null, true)}
          </div>
        </>
      );
      break;
    case "register":
    case "forgot":
      content = (
        <>
          <p>
            {screen === "register"
              ? t(
                  "Подтвердите адрес, чтобы записаться на событие.",
                  "Confirm your email to book places.",
                )
              : t("Отправим ссылку для смены пароля.", "We’ll send a link to reset your password.")}
          </p>
          {form(
            (data) => {
              setEmail(String(data.get("email")));
              if (screen === "register") setProfileName(String(data.get("name")));
              setMailKind(screen === "register" ? "verify" : "reset");
              go("mail");
            },
            <>
              {screen === "register" && field("name", t("Имя", "Name"), "text", "name")}
              {field("email", emailLabel, "email", "email", email)}
              {screen === "register" && (
                <>
                  {field("password", t("Пароль", "Password"), "password", "new-password")}
                  <p className="hint">
                    {t("Не меньше 8 символов для демо.", "At least 8 characters in this demo.")}
                  </p>
                </>
              )}
              {submit(
                screen === "register"
                  ? t("Зарегистрироваться", "Create account")
                  : t("Отправить ссылку", "Send reset link"),
              )}
            </>,
          )}
          {action(
            t("Вернуться ко входу", "Back to sign in"),
            () => go("login"),
            <ArrowLeft />,
            true,
          )}
        </>
      );
      break;
    case "mail":
      content = (
        <>
          <p>
            {t(
              "Если письмо можно отправить, оно придёт на указанный адрес.",
              "If an email can be sent, it will arrive at the address you entered.",
            )}
          </p>
          <p className="address">{email}</p>
          <div className="actions">
            {action(t("Открыть демо-письмо", "Open demo email"), () => go(mailKind), <Mail />)}
            {action(
              t("Отправить ещё раз", "Resend email"),
              () => wait(() => setIssue("sent")),
              null,
              true,
            )}
          </div>
          {issue && notice(t("Запрос на отправку принят", "Email request accepted"))}
        </>
      );
      break;
    case "verify":
    case "reset":
      content = (
        <>
          <p>
            {screen === "verify"
              ? t(
                  "Подтвердите адрес, чтобы завершить регистрацию.",
                  "Confirm your email to complete registration.",
                )
              : t("Задайте новый пароль для входа.", "Choose a new password for your account.")}
          </p>
          {issue &&
            notice(
              t("Ссылка недействительна или истекла", "This link is invalid or expired"),
              t("Запросите новое письмо.", "Request a new email."),
              "error",
            )}
          {issue
            ? action(t("Запросить новую ссылку", "Request a new link"), () => {
                setMailKind(screen === "verify" ? "verify" : "reset");
                setScenario("normal");
                go(screen === "verify" ? "mail" : "forgot");
              })
            : form(
                () => {
                  if (scenario === "link") return setIssue("link");
                  go(screen === "verify" ? "verified" : "login");
                },
                <>
                  {screen === "reset" &&
                    field(
                      "password",
                      t("Новый пароль", "New password"),
                      "password",
                      "new-password",
                    )}
                  {submit(
                    screen === "verify"
                      ? t("Подтвердить адрес", "Confirm email")
                      : t("Сохранить пароль", "Save password"),
                  )}
                </>,
              )}
        </>
      );
      break;
    case "verified":
      content = (
        <>
          {notice(
            t("Адрес подтверждён", "Email confirmed"),
            t(
              "Теперь можно войти и продолжить запись.",
              "You can now sign in and continue booking.",
            ),
            "success",
          )}
          {action(loginLabel, () => go("login"), <ArrowRight />)}
        </>
      );
      break;
    case "self":
      content = (
        <>
          <p>
            {t(
              "Одно место. Используем данные вашего профиля.",
              "One place, using your profile details.",
            )}
          </p>
          <div className="self-profile">
            <span className="profile-icon">
              <UserRound />
            </span>
            <div>
              <strong>{profileName}</strong>
              <p className="address">{email || "anna@example.com"}</p>
            </div>
            <span className="profile-tag">{t("Вы", "You")}</span>
          </div>
          {form(
            book,
            <>
              {issue === "price" &&
                notice(
                  t("Цена изменилась", "The price has changed"),
                  `${money(2800)} → ${money(3200)}. ${t("Подтвердите новую сумму, чтобы создать заказ.", "Confirm the new total to place the order.")}`,
                  "error",
                )}
              {issue === "network" &&
                notice(
                  t("Не получили ответ", "No response received"),
                  t(
                    "Повторите запрос. Второй заказ не будет создан.",
                    "Retry the request. This won’t create another order.",
                  ),
                  "error",
                )}
              <div className="inline-receipt">{statement}</div>
              {submit(
                issue === "price"
                  ? `${t("Подтвердить", "Confirm")} ${money(3200)}`
                  : issue === "network"
                    ? t("Повторить запрос", "Retry request")
                    : t("Подтвердить запись", "Confirm booking"),
              )}
            </>,
          )}
        </>
      );
      break;
    case "booking":
      content = (
        <>
          <p>
            {t(
              "От одного до трёх участников. Можно записать только коллег.",
              "Book for one to three people, including colleagues without an account.",
            )}
          </p>
          {form(
            book,
            <>
              {people.map((person, index) => (
                <fieldset key={person.id} className="person" disabled={pending}>
                  <legend>
                    {t("Участник", "Attendee")} {index + 1}
                  </legend>
                  {people.length > 1 && (
                    <Button
                      className="remove secondary"
                      aria-label={`${t("Убрать участника", "Remove attendee")} ${index + 1}`}
                      onClick={() => {
                        setPeople((current) => current.filter((item) => item.id !== person.id));
                        if (issue === "capacity") setIssue("");
                      }}
                    >
                      <X />
                    </Button>
                  )}
                  <div className="fields">
                    {(["name", "email"] as const).map((key) => (
                      <Field key={key}>
                        <FieldLabel htmlFor={`${key}-${person.id}`}>
                          {key === "name" ? t("Имя и фамилия", "Full name") : emailLabel}
                        </FieldLabel>
                        <Input
                          id={`${key}-${person.id}`}
                          required
                          type={key === "email" ? "email" : "text"}
                          value={person[key]}
                          aria-invalid={
                            (key === "email" && invalidPerson === person.id) || undefined
                          }
                          aria-describedby={
                            key === "email" && invalidPerson === person.id
                              ? `error-${person.id}`
                              : undefined
                          }
                          onChange={(event) => {
                            if (key === "email") setInvalidPerson(undefined);
                            setPerson(person.id, key, event.target.value);
                          }}
                        />
                        {key === "email" && invalidPerson === person.id && (
                          <FieldError id={`error-${person.id}`}>
                            {t(
                              "Укажите другой адрес участника.",
                              "Use a different email address for this attendee.",
                            )}
                          </FieldError>
                        )}
                      </Field>
                    ))}
                  </div>
                </fieldset>
              ))}
              <div className="actions">
                {people.length < 3 &&
                  action(
                    t("Добавить участника", "Add attendee"),
                    () =>
                      setPeople((current) => [...current, { id: nextId++, name: "", email: "" }]),
                    <Plus />,
                    true,
                  )}
                {email &&
                  !people.some((person) => person.email === email) &&
                  people.length < 3 &&
                  action(
                    t("Добавить себя", "Add myself"),
                    () => setPeople((current) => [...current, { id: nextId++, name: "", email }]),
                    <Plus />,
                    true,
                  )}
              </div>
              {issue === "price" &&
                notice(
                  t("Цена изменилась", "The price has changed"),
                  `${money(2800 * people.length)} → ${money(3200 * people.length)}. ${t("Подтвердите новую сумму, чтобы создать заказ.", "Confirm the new total to place the order.")}`,
                  "error",
                )}
              {issue === "capacity" &&
                notice(
                  t("Не хватает мест для группы", "Not enough places for this group"),
                  t(
                    "Сейчас доступно одно место. Никто из группы не записан.",
                    "One place is available. No one in the group was booked.",
                  ),
                  "error",
                )}
              {issue === "network" &&
                notice(
                  t("Не получили ответ", "No response received"),
                  t(
                    "Повторите запрос. Второй заказ не будет создан.",
                    "Retry the request. This won’t create another order.",
                  ),
                  "error",
                )}
              <div className="inline-receipt">{statement}</div>
              {submit(
                issue === "price"
                  ? `${t("Подтвердить", "Confirm")} ${money(3200 * people.length)}`
                  : issue === "network"
                    ? t("Повторить запрос", "Retry request")
                    : t("Создать заказ", "Place order"),
              )}
            </>,
          )}
        </>
      );
      break;
    case "gateway":
      content = (
        <>
          <p>
            {t(
              "Демонстрационный шлюз. Платёжные данные не нужны.",
              "Demo gateway. No payment details needed.",
            )}
          </p>
          {action(
            t("Вернуться к заказу", "Return to order"),
            () => {
              setOrder(2);
              go("order");
            },
            <ArrowRight />,
          )}
        </>
      );
      break;
    case "order":
      content = !signed ? (
        <>
          {notice(t("Войдите, чтобы увидеть заказ", "Sign in to see your order"))}
          {action(loginLabel, () => {
            setResume("order");
            go("login");
          })}
        </>
      ) : scenario === "private" ? (
        notice(t("Заказ недоступен", "Order unavailable"), undefined, "error")
      ) : scenario === "expired" ? (
        <>
          {notice(
            t("Срок брони истёк", "Reservation expired"),
            t("Места больше не удерживаются.", "The places are no longer held."),
            "error",
          )}
          {action(back, () => go("event"), <ArrowLeft />, true)}
        </>
      ) : scenario === "declined" ? (
        <>
          {notice(
            t("Оплата отклонена", "Payment declined"),
            t("Заказ не подтверждён.", "The order is not confirmed."),
            "error",
          )}
          {action(t("Проверить статус", "Check status"), () => wait(() => setIssue("checked")))}
        </>
      ) : order === 3 || scenario === "free" ? (
        <>
          {notice(
            t("Запись подтверждена", "Booking confirmed"),
            t(
              "Места оформлены на всех участников заказа.",
              "Places are confirmed for everyone in the order.",
            ),
            "success",
          )}
          {action(back, () => go("event"), <ArrowLeft />, true)}
        </>
      ) : order === 1 ? (
        <>
          {notice(
            t("Можно оплатить заказ", "Ready for payment"),
            t(
              "После оплаты вы вернётесь на эту страницу.",
              "After payment, you’ll return to this page.",
            ),
          )}
          {action(t("Перейти к оплате", "Go to payment"), () => go("gateway"), <CreditCard />)}
        </>
      ) : (
        <>
          {notice(
            order === 0
              ? t("Готовим оплату", "Preparing payment")
              : t("Ждём подтверждения оплаты", "Waiting for payment confirmation"),
            order === 0
              ? t("Платёжная ссылка ещё не готова.", "The payment link isn’t ready yet.")
              : t(
                  "Вы вернулись из шлюза. Запись ещё не подтверждена.",
                  "You’ve returned from the gateway. Your booking isn’t confirmed yet.",
                ),
          )}
          {action(
            pending ? t("Проверяем…", "Checking…") : t("Проверить статус", "Check status"),
            () => wait(() => setOrder(order === 0 ? 1 : 3)),
          )}
        </>
      );
      break;
  }
  const privateOrder = screen === "order" && (!signed || scenario === "private");
  return (
    <>
      <a className="skip" href="#main">
        {t("К содержанию", "Skip to content")}
      </a>
      <header className="site">
        <div className="wrap mast">
          <a
            className="brand"
            href="?screen=event"
            onClick={(event) => {
              event.preventDefault();
              go("event");
            }}
          >
            <img src="/mark.svg" alt="" width="32" height="32" />
            EventHub
          </a>
          <div className="mast-actions">
            {signed &&
              action(
                t("Выйти", "Sign out"),
                () => {
                  setSigned(false);
                  setPeople([{ id: 1, name: "", email: "" }]);
                  setEmail("");
                  if (screen === "order") setResume("order");
                  go("login");
                },
                null,
                true,
              )}
            {["RU", "EN"].map((name, index) => (
              <Button
                key={name}
                className="language secondary"
                aria-pressed={lang === index}
                onClick={() => setLang(index)}
              >
                {name}
              </Button>
            ))}
          </div>
        </div>
      </header>
      <div className="signal">
        <div className="wrap banner">
          {screen !== "event" && action(back, () => go("event"), <ArrowLeft />, true)}
          <h1 ref={heading} tabIndex={-1}>
            {privateOrder ? t("Заказ", "Order") : titles[screen][lang]}
          </h1>
        </div>
      </div>
      <main
        id="main"
        className={`wrap workspace ${compact ? "compact" : ""} ${privateOrder ? "private" : ""}`}
      >
        {screen !== "event" && !privateOrder && (
          <ol className="stages" aria-label={t("Этапы записи", "Booking steps")}>
            {[t("Аккаунт", "Account"), t("Запись", "Booking"), t("Заказ", "Order")].map(
              (label, index) => (
                <li key={label} aria-current={stage === index ? "step" : undefined}>
                  <span aria-hidden="true">
                    {index < stage ? <Check /> : String(index + 1).padStart(2, "0")}
                  </span>
                  {label}
                </li>
              ),
            )}
          </ol>
        )}
        <div className="work" key={screen}>
          {content}
        </div>
        {!privateOrder && (
          <div className={screen === "booking" || screen === "self" ? "rail booking-rail" : "rail"}>
            {statement}
          </div>
        )}
      </main>
      <footer>
        <div className="wrap lab">
          <strong>{t("Прототип", "Prototype")}</strong>
          <details>
            <summary>{t("Экраны и сценарии", "Screens and scenarios")}</summary>
            <nav aria-label={t("Экраны", "Screens")}>
              {(Object.keys(titles) as Screen[]).map((key) => (
                <Button
                  className="secondary"
                  key={key}
                  aria-current={screen === key ? "page" : undefined}
                  onClick={() => {
                    if (["self", "booking", "order", "gateway"].includes(key)) setSigned(true);
                    go(key);
                  }}
                >
                  {titles[key][lang]}
                </Button>
              ))}
            </nav>
            <nav aria-label={t("Сценарии", "Scenarios")}>
              {(Object.keys(scenarios) as Scenario[]).map((key) => (
                <Button
                  className="secondary"
                  key={key}
                  aria-pressed={scenario === key}
                  onClick={() => {
                    setScenario(key);
                    setIssue("");
                    setRepriced(false);
                  }}
                >
                  {scenarios[key][lang]}
                </Button>
              ))}
            </nav>
            <nav aria-label={t("Компоновка", "Layout")}>
              <Button
                className="secondary"
                aria-pressed={!compact}
                onClick={() => setCompact(false)}
              >
                {t("Итог сбоку", "Side summary")}
              </Button>
              <Button className="secondary" aria-pressed={compact} onClick={() => setCompact(true)}>
                {t("Итог в потоке", "Inline summary")}
              </Button>
            </nav>
          </details>
        </div>
      </footer>
    </>
  );
}

createRoot(document.getElementById("root")!).render(<App />);
