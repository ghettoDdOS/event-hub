import { spawnSync } from "node:child_process";
import { randomBytes } from "node:crypto";
import { open, readFile, unlink } from "node:fs/promises";
import { isIPv4 } from "node:net";
import { isAbsolute } from "node:path";
import { fileURLToPath } from "node:url";

import { eventhubOrigins, loadProfile } from "./scenario.mjs";

const dedicated = /^eventhub-acceptance-[a-z0-9][a-z0-9-]{0,40}$/;
const uuid = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/;
const utc = /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/;

export function checkTarget(project, origin, containers) {
  const origins = eventhubOrigins(origin);
  if (!dedicated.test(project)) throw new Error("Expected a dedicated Compose project.");
  for (const [service, container] of Object.entries(containers)) {
    const labels = container?.Config?.Labels;
    if (
      labels?.["com.docker.compose.project"] !== project ||
      labels?.["com.docker.compose.service"] !== service ||
      !container.State?.Running
    ) {
      throw new Error("Running Compose project/service does not match the confirmed project.");
    }
  }
  const { edge, api, postgres } = containers;
  const listener = edge.Config.Env.find((value) => value.startsWith("EDGE_HTTPS_PORT="));
  const port = /^EDGE_HTTPS_PORT=([1-9]\d{0,4})$/.exec(listener ?? "")?.[1];
  const bindings = port && edge.NetworkSettings.Ports?.[`${port}/tcp`];
  const target = new URL(origin);
  if (
    bindings?.length !== 1 ||
    bindings[0].HostIp !== "127.0.0.1" ||
    bindings[0].HostPort !== target.port ||
    !edge.Config.Env.includes(`WEB_HOST=${target.hostname}`) ||
    !edge.Config.Env.includes(`API_HOST=${new URL(origins.api).hostname}`) ||
    !edge.Config.Env.includes(`CMS_HOST=${new URL(origins.cms).hostname}`) ||
    !api.Config.Env.includes(`WEB_ORIGIN=${origin}`)
  ) {
    throw new Error("HTTPS target does not match the running edge and API.");
  }
  const network = `${project}_product`;
  const address = postgres.NetworkSettings.Networks?.[network]?.IPAddress;
  if (!isIPv4(address) || !isIPv4(api.NetworkSettings.Networks?.[network]?.IPAddress)) {
    throw new Error("API and database are not on the dedicated project network.");
  }
  return address;
}

export function checkEvents(expected, rows, now) {
  const opening = Date.parse(expected[0].opensAt);
  const end = opening + loadProfile.windowMs;
  for (const [index, event] of expected.entries()) {
    const row = rows.find(({ id }) => id === event.id);
    if (
      !row ||
      row.status !== "published" ||
      row.capacity !== event.capacity ||
      row.priceMinor !== event.priceMinor ||
      Date.parse(row.opensAt) !== Date.parse(event.opensAt) ||
      (event.titleRu !== undefined && row.titleRu !== event.titleRu) ||
      (event.titleEn !== undefined && row.titleEn !== event.titleEn)
    ) {
      throw new Error("Published CMS event terms do not match the load manifest.");
    }
    if ([row.orders, row.registrations, row.periods, row.occupied].some((count) => count !== 0)) {
      throw new Error(`The ${index === 0 ? "800-place" : "one-place"} event is not empty.`);
    }
    const close = Date.parse(row.startsAt) - (event.priceMinor > 0 ? 900_000 : 0);
    if (!(close > end) || (index === 0 ? !(opening > now) : Date.parse(event.opensAt) > now)) {
      throw new Error("Registration window does not cover the planned run and last-place race.");
    }
  }
}

export function cohort(window, password) {
  return Array.from({ length: loadProfile.users }, (_, index) => ({
    email: `participant-${index + 1}@${window}.load.acceptance.test`,
    password,
  }));
}

function command(file, args, input) {
  const result = spawnSync(file, args, {
    encoding: "utf8",
    input,
    maxBuffer: 8 * 1024 * 1024,
    timeout: 30_000,
  });
  if (result.status !== 0) {
    if (file === "docker" && args[0] === "exec") {
      if (result.status === 2)
        throw new Error("API database target does not match the confirmed project.");
      if (result.status === 3)
        throw new Error("Event state changed or is not empty; no cohort was written.");
    }
    throw new Error(`Command failed: ${file} ${args[0] ?? ""}.`);
  }
  return result.stdout.trim();
}

function requireLocalDocker() {
  const context = command("docker", ["context", "show"]);
  const endpoint =
    (!process.env.DOCKER_CONTEXT && process.env.DOCKER_HOST) ||
    JSON.parse(command("docker", ["context", "inspect", context]))[0]?.Endpoints?.docker?.Host;
  if (!endpoint?.startsWith("unix:///")) {
    throw new Error("Preparation requires a local Docker daemon over a Unix socket.");
  }
}

function inspect(project, service, allowReplicas = false) {
  const ids = command("docker", [
    "ps",
    "-q",
    "--no-trunc",
    "--filter",
    `label=com.docker.compose.project=${project}`,
    "--filter",
    `label=com.docker.compose.service=${service}`,
  ])
    .split(/\s+/)
    .filter(Boolean);
  if (!ids.length || (!allowReplicas && ids.length !== 1)) {
    throw new Error(`Expected running Compose service ${service} in the confirmed project.`);
  }
  return JSON.parse(command("docker", ["container", "inspect", ...ids]));
}

function env(name, pattern) {
  const value = process.env[name];
  if (!value || (pattern && !pattern.test(value))) throw new Error(`Invalid ${name}.`);
  return value;
}

function event(suffix, capacity) {
  const title = /^[^<>&\r\n]+$/u;
  return {
    id: env(`ACCEPTANCE_${suffix}EVENT_ID`, uuid),
    capacity,
    priceMinor: Number(
      env(`ACCEPTANCE_${suffix}PRICE_MINOR`, suffix ? /^(0|[1-9]\d{0,9})$/ : /^[1-9]\d{0,9}$/),
    ),
    opensAt: env(`ACCEPTANCE_${suffix}OPENS_AT`, utc),
    titleRu: env(`ACCEPTANCE_${suffix}TITLE_RU`, title),
    titleEn: env(`ACCEPTANCE_${suffix}TITLE_EN`, title),
  };
}

async function main(mode) {
  if (process.argv.length !== 3 || !["preflight", "seed"].includes(mode)) {
    throw new Error("Usage: node infra/acceptance/prepare.mjs preflight|seed");
  }
  const project = env("PRODUCT_PROJECT", dedicated);
  const origin = env("ACCEPTANCE_WEB_ORIGIN");
  if (
    env("ACCEPTANCE_CONFIRM_PROJECT") !== project ||
    env("ACCEPTANCE_CONFIRM_ORIGIN") !== origin
  ) {
    throw new Error("Confirm the exact dedicated Compose project and HTTPS target.");
  }
  eventhubOrigins(origin);
  const window = env("ACCEPTANCE_WINDOW", /^[a-z0-9][a-z0-9-]{0,39}$/);
  const events = [event("", loadProfile.capacity), event("RACE_", 1)];
  if (events[0].id === events[1].id) throw new Error("Expected two distinct CMS event IDs.");
  requireLocalDocker();
  const [edge] = inspect(project, "edge");
  const [postgres] = inspect(project, "postgres");
  const apis = inspect(project, "api", true);
  const address = checkTarget(project, origin, { edge, api: apis[0], postgres });
  for (const api of apis.slice(1)) checkTarget(project, origin, { edge, api, postgres });

  command(process.execPath, [fileURLToPath(new URL("./run.mjs", import.meta.url)), "ready"]);
  const source = await readFile(new URL("./prepare-db.php", import.meta.url), "utf8");
  const db = (container, data) =>
    JSON.parse(
      command(
        "docker",
        ["exec", "-i", container.Id, "php", "-r", source.slice(5)],
        JSON.stringify({ address, origin, ids: events.map(({ id }) => id), ...data }),
      ),
    );
  const observed = db(apis[0], {});
  checkEvents(events, observed.events, Date.parse(observed.now));
  for (const api of apis.slice(1)) db(api, {});
  if (mode === "preflight") {
    console.log(JSON.stringify({ project, window, events: observed.events }));
    return;
  }

  const path = env("ACCEPTANCE_ACCOUNTS_FILE");
  if (!isAbsolute(path)) throw new Error("Use a new absolute path in a private directory.");
  const password = randomBytes(32).toString("hex");
  const file = await open(path, "wx", 0o600);
  let seedAttempted = false;
  try {
    await file.writeFile(JSON.stringify(cohort(window, password)));
    await file.sync();
    seedAttempted = true;
    const seeded = db(apis[0], {
      expected: observed.events,
      window,
      password,
      users: loadProfile.users,
    });
    if (seeded.created !== loadProfile.users) throw new Error("Could not verify the cohort size.");
    console.log(`Created ${seeded.created} verified synthetic participants in ${project}.`);
  } catch (error) {
    if (!seedAttempted) await unlink(path);
    else
      console.error(
        "Private accounts file retained: verify the DB outcome before attempting another seed.",
      );
    throw error;
  } finally {
    await file.close();
  }
}

if (fileURLToPath(import.meta.url) === process.argv[1]) {
  try {
    await main(process.argv[2]);
  } catch (error) {
    console.error(
      error instanceof SyntaxError
        ? "Invalid preparation response."
        : (error.code ?? error.message),
    );
    process.exitCode = 1;
  }
}
