import { afterEach, describe, expect, it, vi } from "vitest";

afterEach(() => {
  vi.unstubAllEnvs();
  vi.doUnmock("@sentry/nextjs");
  vi.resetModules();
});

describe("optional monitoring without a DSN", () => {
  it.each([undefined, "", "   "])("does not load the browser SDK for %j", async (dsn) => {
    vi.stubEnv("NEXT_PUBLIC_SENTRY_DSN", dsn);
    const loaded = vi.fn();
    vi.doMock("@sentry/nextjs", () => {
      loaded();
      throw new Error("The disabled browser must not load the SDK");
    });
    const { captureBrowserError } = await import("../../src/_app/monitoring/browser");
    await expect(captureBrowserError(new Error("local only"))).resolves.toBeUndefined();
    expect(loaded).not.toHaveBeenCalled();
  });

  it.each([undefined, "", "   "])("does not load the server SDK for %j", async (dsn) => {
    vi.stubEnv("SENTRY_DSN", dsn);
    vi.stubEnv("NEXT_RUNTIME", "nodejs");
    vi.doMock("@sentry/nextjs", () => {
      throw new Error("The disabled server must not load the SDK");
    });
    const { register, onRequestError } = await import("../../instrumentation");
    await expect(register()).resolves.toBeUndefined();
    await expect(
      onRequestError(
        new Error("local only"),
        { path: "/en", method: "GET", headers: {} },
        {
          routerKind: "App Router",
          routePath: "/[locale]",
          routeType: "render",
          renderSource: "react-server-components",
          revalidateReason: undefined,
        },
      ),
    ).resolves.toBeUndefined();
  });
});

describe("monitoring wiring with an in-memory SDK double", () => {
  // This is deliberately not a DSN and never reaches the real SDK or a transport.
  const localSetting = "unit-only-no-transport";
  const errorOptions = {
    defaultIntegrations: false,
    sendClientReports: false,
    tracePropagationTargets: [],
    dataCollection: {
      userInfo: false,
      cookies: false,
      httpHeaders: false,
      httpBodies: [],
      urlQueryParams: false,
      stackFrameVariables: false,
      frameContextLines: 0,
    },
  };

  it("initializes the browser once and waits before capturing React errors", async () => {
    vi.stubEnv("NEXT_PUBLIC_SENTRY_DSN", ` ${localSetting} `);
    const init = vi.fn();
    const captureException = vi.fn();
    const handler = { name: "GlobalHandlers" };
    vi.doMock("@sentry/nextjs", () => ({
      init,
      captureException,
      globalHandlersIntegration: () => handler,
    }));
    const { captureBrowserError } = await import("../../src/_app/monitoring/browser");
    const error = new Error("in-memory only");
    await captureBrowserError(error);
    await captureBrowserError(error);
    expect(init).toHaveBeenCalledExactlyOnceWith({
      ...errorOptions,
      dsn: localSetting,
      integrations: [handler],
    });
    expect(captureException).toHaveBeenCalledTimes(2);
    expect(captureException).toHaveBeenLastCalledWith(error);
  });

  it("does not turn a failed optional browser chunk into an unhandled rejection", async () => {
    vi.stubEnv("NEXT_PUBLIC_SENTRY_DSN", localSetting);
    vi.doMock("@sentry/nextjs", () => {
      throw new Error("chunk unavailable");
    });
    const { captureBrowserError } = await import("../../src/_app/monitoring/browser");
    await expect(captureBrowserError(new Error("local only"))).resolves.toBeUndefined();
  });

  it("initializes Node request-error capture with no tracing or request data collection", async () => {
    vi.stubEnv("SENTRY_DSN", ` ${localSetting} `);
    vi.stubEnv("NEXT_RUNTIME", "nodejs");
    const init = vi.fn();
    const captureRequestError = vi.fn(async () => undefined);
    vi.doMock("@sentry/nextjs", () => ({ init, captureRequestError }));
    const { register, onRequestError } = await import("../../instrumentation");
    await register();
    expect(init).toHaveBeenCalledExactlyOnceWith({ ...errorOptions, dsn: localSetting });
    const args: Parameters<typeof onRequestError> = [
      new Error("in-memory only"),
      { path: "/en", method: "GET", headers: {} },
      {
        routerKind: "App Router",
        routePath: "/[locale]",
        routeType: "render",
        renderSource: "react-server-components",
        revalidateReason: undefined,
      },
    ];
    await onRequestError(...args);
    expect(captureRequestError).toHaveBeenCalledExactlyOnceWith(...args);
  });

  it("does not load the Node SDK in the Edge runtime", async () => {
    vi.stubEnv("SENTRY_DSN", localSetting);
    vi.stubEnv("NEXT_RUNTIME", "edge");
    vi.doMock("@sentry/nextjs", () => {
      throw new Error("Node monitoring must not load at the proxy boundary");
    });
    const { register } = await import("../../instrumentation");
    await expect(register()).resolves.toBeUndefined();
  });
});
