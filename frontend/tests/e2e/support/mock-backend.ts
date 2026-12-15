import type { BrowserContext, Request, Route } from "@playwright/test";

/**
 * MOCKED BACKEND for browser tests.
 *
 * Intercepts requests to the Laravel API in the browser and answers them from
 * in-memory state. It reproduces the documented AIT-017 contracts (response
 * envelope, status codes, CSRF cookie/header exchange) but it is NOT Laravel:
 * these tests do not prove real Sanctum, CORS, cookie or session behavior.
 * See tests/e2e/integration for the real-backend suite.
 */

export const BACKEND_ORIGIN = "http://localhost:8000";
const FRONTEND_ORIGINS = ["http://localhost:3100", "http://localhost:3000"];
const REQUEST_ID = "01KCE2EREQAEST0000000000AA";

type TenantRole = "tenant_owner" | "tutor" | "student";

export interface MockTenant {
  public_id: string;
  name: string;
  slug: string;
  membership_public_id: string;
  roles: TenantRole[];
}

export interface MockUser {
  public_id: string;
  name: string;
  email: string;
  password: string;
  platformAdmin?: boolean;
  mustChangePassword?: boolean;
  tenants: MockTenant[];
}

const TUTOR = [
  "students.view",
  "students.manage",
  "classes.view",
  "classes.manage",
  "examinations.view",
  "examinations.manage",
  "marking_schemes.view",
  "marking_schemes.manage",
  "marking_schemes.approve",
  "submissions.view",
  "ai_marking.review",
  "ai_marking.correct",
  "results.view",
  "results.publish",
  "reports.view",
  "reports.export",
];

const ROLE_PERMISSIONS: Record<TenantRole, string[]> = {
  tenant_owner: [
    ...TUTOR,
    "tenant.settings.view",
    "tenant.settings.manage",
    "tenant.users.view",
    "tenant.users.manage",
    "academics.administer",
    "ai_usage.view",
    "ai_credentials.manage",
  ],
  tutor: TUTOR,
  student: [
    "student.classes.view",
    "student.examinations.view",
    "student.submissions.create",
    "student.submissions.view",
    "student.results.view",
    "student.reports.download",
  ],
};

export const TENANTS = {
  alpha: {
    public_id: "01KCE2ETENANTA000000000000",
    name: "Alpha Tuition",
    slug: "alpha-tuition",
    membership_public_id: "01KCE2EMEMBERA000000000000",
  },
  beta: {
    public_id: "01KCE2ETENANTB000000000000",
    name: "Beta Academy",
    slug: "beta-academy",
    membership_public_id: "01KCE2EMEMBERB000000000000",
  },
} as const;

export const USERS = {
  tutor: {
    public_id: "01KCE2EDSER000000000000001",
    name: "Nimal Perera",
    email: "tutor@example.test",
    password: "correct-horse",
    tenants: [{ ...TENANTS.alpha, roles: ["tutor"] }],
  },
  multi: {
    public_id: "01KCE2EDSER000000000000002",
    name: "Kamala Silva",
    email: "owner@example.test",
    password: "correct-horse",
    tenants: [
      { ...TENANTS.alpha, roles: ["tenant_owner", "tutor"] },
      { ...TENANTS.beta, roles: ["student"] },
    ],
  },
  student: {
    public_id: "01KCE2EDSER000000000000003",
    name: "Saman Kumara",
    email: "student@example.test",
    password: "correct-horse",
    tenants: [{ ...TENANTS.alpha, roles: ["student"] }],
  },
} satisfies Record<string, MockUser>;

function envelope(data: unknown, message = "Request completed successfully.") {
  return { success: true, message, data, meta: null, errors: null, request_id: REQUEST_ID };
}

function errorBody(code: string, message: string, fields: Record<string, string[]> | null = null) {
  return {
    success: false,
    message,
    data: null,
    meta: null,
    errors: { code, fields },
    request_id: REQUEST_ID,
  };
}

function profile(user: MockUser) {
  return {
    public_id: user.public_id,
    name: user.name,
    email: user.email,
    email_verified: true,
    must_change_password: user.mustChangePassword === true,
    platform_roles: user.platformAdmin ? ["platform_admin"] : [],
    platform_permissions: user.platformAdmin
      ? ["platform.tenants.manage", "platform.tenants.view", "platform.usage.view"]
      : [],
    tenants: user.tenants.map((tenant) => ({
      public_id: tenant.public_id,
      name: tenant.name,
      slug: tenant.slug,
      membership_public_id: tenant.membership_public_id,
    })),
  };
}

export interface RecordedCall {
  method: string;
  path: string;
  headers: Record<string, string>;
}

export type MockExtension = (args: {
  backend: MockBackend;
  route: Route;
  request: Request;
  path: string;
  method: string;
  user: MockUser;
}) => Promise<boolean>;

export function mockEnvelope(data: unknown, message = "Request completed successfully.") {
  return envelope(data, message);
}

export function mockError(
  code: string,
  message: string,
  fields: Record<string, string[]> | null = null,
) {
  return errorBody(code, message, fields);
}

export class MockBackend {
  sessionUser: MockUser | null = null;
  csrfToken: string | null = null;
  calls: RecordedCall[] = [];
  /** Additional route handlers (return true when handled). */
  extensions: MockExtension[] = [];
  /** Optional per-path overrides, e.g. to simulate failures. */
  overrides = new Map<string, (route: Route, request: Request) => Promise<void>>();

  constructor(
    private readonly context: BrowserContext,
    readonly users: MockUser[] = [...Object.values(USERS)],
  ) {}

  async install() {
    await this.context.route(`${BACKEND_ORIGIN}/**`, (route, request) =>
      this.handle(route, request),
    );
  }

  async signInAs(user: MockUser) {
    this.sessionUser = user;
  }

  /** Simulates the backend session expiring server-side. */
  expireSession() {
    this.sessionUser = null;
  }

  callsTo(path: string) {
    return this.calls.filter((call) => call.path === path);
  }

  private corsHeaders(request: Request): Record<string, string> {
    const origin = request.headers()["origin"] ?? "";

    return FRONTEND_ORIGINS.includes(origin)
      ? {
          "access-control-allow-origin": origin,
          "access-control-allow-credentials": "true",
          "access-control-allow-headers": "accept, content-type, x-xsrf-token, x-requested-with",
          "access-control-allow-methods": "GET, POST, PUT, PATCH, DELETE, OPTIONS",
          "access-control-expose-headers": "X-Request-ID, Retry-After",
          vary: "Origin",
        }
      : {};
  }

  async json(route: Route, request: Request, status: number, body: unknown, extra = {}) {
    await route.fulfill({
      status,
      contentType: "application/json",
      headers: { ...this.corsHeaders(request), "cache-control": "no-store", ...extra },
      body: JSON.stringify(body),
    });
  }

  requireCsrf(request: Request): boolean {
    const header = request.headers()["x-xsrf-token"];

    return this.csrfToken !== null && header === encodeURIComponent(this.csrfToken);
  }

  private async handle(route: Route, request: Request) {
    const url = new URL(request.url());
    const method = request.method();

    if (method === "OPTIONS") {
      await route.fulfill({ status: 204, headers: this.corsHeaders(request) });
      return;
    }

    this.calls.push({ method, path: url.pathname, headers: request.headers() });

    const override = this.overrides.get(url.pathname);
    if (override) {
      await override(route, request);
      return;
    }

    if (url.pathname === "/sanctum/csrf-cookie" && method === "GET") {
      this.csrfToken = `csrf-${Date.now()}`;
      await this.context.addCookies([
        {
          name: "XSRF-TOKEN",
          value: encodeURIComponent(this.csrfToken),
          domain: "localhost",
          path: "/",
        },
      ]);
      await route.fulfill({ status: 204, headers: this.corsHeaders(request) });
      return;
    }

    const path = url.pathname.replace("/api/v1", "");

    if (path === "/auth/login" && method === "POST") {
      if (!this.requireCsrf(request)) {
        return this.json(route, request, 419, errorBody("SESSION_EXPIRED", "Session expired."));
      }

      const body = request.postDataJSON() as { email?: string; password?: string };
      const user = this.users.find(
        (candidate) => candidate.email === body.email && candidate.password === body.password,
      );

      if (!user) {
        return this.json(
          route,
          request,
          422,
          errorBody("VALIDATION_ERROR", "Validation failed.", {
            email: ["The provided credentials are invalid."],
          }),
        );
      }

      this.sessionUser = user;
      return this.json(route, request, 200, envelope(profile(user), "Signed in successfully."));
    }

    if (!this.sessionUser) {
      return this.json(
        route,
        request,
        401,
        errorBody("UNAUTHENTICATED", "Authentication required."),
      );
    }

    const user = this.sessionUser;

    if (path === "/auth/logout" && method === "POST") {
      if (!this.requireCsrf(request)) {
        return this.json(route, request, 419, errorBody("SESSION_EXPIRED", "Session expired."));
      }

      this.sessionUser = null;
      return this.json(route, request, 200, envelope(null, "Signed out successfully."));
    }

    if (path === "/auth/me" && method === "GET") {
      return this.json(route, request, 200, envelope(profile(user)));
    }

    if (path === "/auth/tenants" && method === "GET") {
      return this.json(route, request, 200, envelope(profile(user).tenants));
    }

    for (const extension of this.extensions) {
      if (await extension({ backend: this, route, request, path, method, user })) {
        return;
      }
    }

    const contextMatch = path.match(/^\/tenants\/([^/]+)\/auth\/context$/);

    if (contextMatch && method === "GET") {
      const membership = user.tenants.find((tenant) => tenant.slug === contextMatch[1]);

      if (!membership) {
        return this.json(route, request, 404, errorBody("NOT_FOUND", "Resource not found."));
      }

      const { roles, ...tenant } = membership;
      return this.json(
        route,
        request,
        200,
        envelope({
          tenant: { public_id: tenant.public_id, name: tenant.name, slug: tenant.slug },
          membership_public_id: tenant.membership_public_id,
          roles: [...roles].sort(),
          permissions: Array.from(new Set(roles.flatMap((role) => ROLE_PERMISSIONS[role]))).sort(),
        }),
      );
    }

    return this.json(route, request, 404, errorBody("NOT_FOUND", "Resource not found."));
  }
}
