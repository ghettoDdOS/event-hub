"use client";

import NextError from "next/error";
import { useEffect } from "react";

import { captureBrowserError } from "../src/_app/monitoring/browser";

export default function GlobalError({ error }: { error: Error & { digest?: string } }) {
  useEffect(() => {
    void captureBrowserError(error);
  }, [error]);

  return (
    <html lang="en">
      <body>
        <NextError statusCode={0} />
      </body>
    </html>
  );
}
