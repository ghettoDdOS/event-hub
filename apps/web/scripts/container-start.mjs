import "../.next/validate-env.mjs";

process.env.HOSTNAME = process.env.WEB_HOST ?? "0.0.0.0";
await import("../server.js");
