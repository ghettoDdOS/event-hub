import assert from "node:assert/strict";
import { createConnection } from "node:net";
import { pathToFileURL } from "node:url";

export async function sendMail({
  host = "smtp",
  port = 1025,
  marker,
  timeout = 15_000,
}: {
  host?: string;
  port?: number;
  marker: string;
  timeout?: number;
}) {
  const socket = createConnection({ host, port });
  socket.setEncoding("utf8");
  let buffer = "";
  const replies: number[] = [];
  let waiting: { resolve: (status: number) => void; reject: (error: Error) => void } | undefined;
  let failure: Error | undefined;
  const fail = (error: Error) => {
    failure = error;
    waiting?.reject(error);
    waiting = undefined;
  };
  socket.setTimeout(timeout, () => socket.destroy(new Error("SMTP timeout")));
  socket.on("error", fail);
  socket.on("close", () => fail(new Error("SMTP closed before acknowledgement")));
  socket.on("data", (chunk) => {
    buffer += chunk;
    for (;;) {
      const end = buffer.indexOf("\r\n");
      if (end < 0) break;
      const line = buffer.slice(0, end);
      buffer = buffer.slice(end + 2);
      if (!/^\d{3} /.test(line)) continue;
      if (waiting) {
        const waiter = waiting;
        waiting = undefined;
        waiter.resolve(Number(line.slice(0, 3)));
      } else replies.push(Number(line.slice(0, 3)));
    }
  });
  const reply = async (expected: number) => {
    if (failure) throw failure;
    const status = replies.length
      ? replies.shift()
      : await new Promise<number>((resolve, reject) => {
          waiting = { resolve, reject };
        });
    assert.equal(status, expected, "SMTP server acknowledgement");
  };
  const command = async (line: string, status: number) => {
    socket.write(line + "\r\n");
    await reply(status);
  };
  try {
    await reply(220);
    await command("EHLO eventhub.test", 250);
    await command("MAIL FROM:<sender@example.test>", 250);
    await command("RCPT TO:<receiver@example.test>", 250);
    await command("DATA", 354);
    await command(
      `From: sender@example.test\r\nTo: receiver@example.test\r\nSubject: ${marker}\r\nMessage-ID: <${marker}@example.test>\r\n\r\n${marker}\r\n.`,
      250,
    );
    await command("QUIT", 221);
    return { accepted: true, marker };
  } finally {
    socket.destroy();
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [, , host, port, marker] = process.argv;
  console.log(JSON.stringify(await sendMail({ host, port: Number(port), marker })));
}
