import * as schemas from "@eventhub/api-client/schemas";
import { expect, it } from "vitest";

const registration = {
  name: "Ирина",
  email: " Имя.Тест+Событие@Домен.РФ ",
  password: " A password with spaces ",
  locale: "ru",
};

it("passes internationalized e-mail and the exact password to the server", () => {
  expect(schemas.registrationInputSchema).toBeDefined();
  expect(schemas.registrationInputSchema.parse(registration)).toEqual(registration);
  expect(schemas.loginInputSchema.parse({ email: registration.email, password: "a" })).toEqual({
    email: registration.email,
    password: "a",
  });
});

it.each([{ role: "admin" }, { roles: ["organizer"] }, { employee: true }])(
  "rejects registration with caller-supplied privileges: %j",
  (privilege) => {
    expect(schemas.registrationInputSchema).toBeDefined();
    expect(
      schemas.registrationInputSchema.safeParse({ ...registration, ...privilege }).success,
    ).toBe(false);
  },
);

it("counts supplementary characters as one code point each in new passwords", () => {
  expect(schemas.newPasswordSchema).toBeDefined();
  expect(schemas.newPasswordSchema.safeParse("🔒".repeat(11)).success).toBe(false);
  expect(schemas.newPasswordSchema.safeParse("🔒".repeat(128)).success).toBe(true);
  expect(schemas.newPasswordSchema.safeParse("🔒".repeat(129)).success).toBe(false);
});

it("preserves the distinct control-character policies for identity fields", () => {
  for (const control of ["\0", "\x1f", "\x7f", "\x9f"]) {
    expect(schemas.emailAddressSchema.safeParse(`user${control}@example.test`).success).toBe(false);
    expect(schemas.emailAddressSchema.safeParse(`user@example${control}.test`).success).toBe(false);
    expect(schemas.displayNameSchema.safeParse(`Name${control}`).success).toBe(false);
    const password = `password value${control}`;
    const login = { email: registration.email, password };
    expect(schemas.newPasswordSchema.safeParse(password).success).toBe(control !== "\0");
    expect(schemas.loginInputSchema.safeParse(login).success).toBe(control !== "\0");
  }
  expect(schemas.displayNameSchema.safeParse("Имя🔒").success).toBe(true);
  expect(schemas.emailAddressSchema.safeParse("\t𐐀@домен.рф \t").success).toBe(true);
});

it("requires proof and an exact new password to activate an account", () => {
  const proof = `Ab_${"a".repeat(39)}A`;
  const body = { proof, password: registration.password };
  const schema = schemas.verifyAccountEmailBodySchema;
  expect(schema.safeParse({ proof }).success).toBe(false);
  expect(schema.parse(body)).toEqual(body);
  expect(schema.safeParse({ ...body, proof: `${proof}\n` }).success).toBe(false);
  expect(schema.safeParse({ ...body, password: "too short" }).success).toBe(false);
  expect(schema.safeParse({ ...body, email: registration.email }).success).toBe(false);
});
