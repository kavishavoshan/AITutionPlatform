import { TENANTS, mockEnvelope, mockError, type MockBackend, type MockUser } from "./mock-backend";

/**
 * MOCKED tenant administration endpoints (AIT-019/020) for browser tests.
 * Implements the documented contracts for one tenant (alpha-tuition) with
 * in-memory state. It is not Laravel and proves no backend behaviour.
 */

interface Member {
  membership_public_id: string;
  user: MockUser;
  roles: string[];
  active: boolean;
  display_name: string;
  contact_phone: string | null;
  bio: string | null;
}

let counter = 0;
const nextId = (prefix: string) => {
  counter += 1;
  return `${prefix}${String(counter).padStart(26 - prefix.length, "0")}`;
};

export function installTenantAdminMock(backend: MockBackend) {
  const settings = {
    tenant: {
      public_id: TENANTS.alpha.public_id,
      slug: TENANTS.alpha.slug,
      status: "active",
      activated_at: "2026-12-01T00:00:00+00:00",
      created_at: "2026-12-01T00:00:00+00:00",
    },
    profile: {
      name: TENANTS.alpha.name,
      description: null,
      contact_email: null,
      contact_phone: null,
    },
    preferences: { timezone: "Asia/Colombo", locale: "en" },
    branding: { primary_color: null as string | null, tagline: null as string | null },
    publication: { mode: "manual", automatic_enabled: false },
    upload_limits: {
      max_file_size_mb: 10,
      max_pages: 10,
      allowed_mime_types: ["application/pdf", "image/jpeg", "image/png", "image/webp"],
    },
    platform_limits: {
      max_file_size_mb: 10,
      max_pages: 10,
      allowed_mime_types: ["application/pdf", "image/jpeg", "image/png", "image/webp"],
    },
  };

  const members: Member[] = backend.users.flatMap((user) =>
    user.tenants
      .filter((tenant) => tenant.slug === TENANTS.alpha.slug)
      .map((tenant) => ({
        membership_public_id:
          tenant.membership_public_id === TENANTS.alpha.membership_public_id
            ? nextId("01KCE2EMEM")
            : tenant.membership_public_id,
        user,
        roles: [...tenant.roles],
        active: true,
        display_name: user.name,
        contact_phone: null,
        bio: null,
      })),
  );

  const present = (member: Member, actor: MockUser) => ({
    membership_public_id: member.membership_public_id,
    user_public_id: member.user.public_id,
    name: member.display_name,
    email: member.user.email,
    membership_status: member.active ? "active" : "disabled",
    account_status: "active",
    roles: [...member.roles].sort(),
    password_change_pending: member.user.mustChangePassword === true,
    is_current_user: member.user === actor,
    joined_at: "2026-12-01T00:00:00+00:00",
    disabled_at: member.active ? null : "2026-12-02T00:00:00+00:00",
    tutor_profile: {
      display_name: member.display_name,
      contact_phone: member.contact_phone,
      bio: member.bio,
    },
  });

  const isOwner = (user: MockUser) =>
    members.some(
      (member) => member.user === user && member.active && member.roles.includes("tenant_owner"),
    );

  backend.extensions.push(async ({ backend: b, route, request, path, method, user }) => {
    // Password change (reachable while a change is pending).
    if (path === "/auth/password" && method === "PUT") {
      const body = request.postDataJSON() as { current_password: string; password: string };
      if (body.current_password !== user.password) {
        await b.json(
          route,
          request,
          422,
          mockError("VALIDATION_ERROR", "Validation failed.", {
            current_password: ["The password is incorrect."],
          }),
        );
        return true;
      }
      user.password = body.password;
      user.mustChangePassword = false;
      await b.json(route, request, 200, mockEnvelope(null, "Password changed successfully."));
      return true;
    }

    const match = path.match(
      /^\/tenants\/alpha-tuition\/(settings|users)(?:\/([^/]+))?(?:\/(.+))?$/,
    );
    if (!match) {
      return false;
    }

    if (user.mustChangePassword) {
      await b.json(
        route,
        request,
        403,
        mockError("PASSWORD_CHANGE_REQUIRED", "Change your password."),
      );
      return true;
    }

    if (!isOwner(user)) {
      await b.json(route, request, 403, mockError("FORBIDDEN", "Access denied."));
      return true;
    }

    const [, resource, id, action] = match;

    if (resource === "settings") {
      if (method === "PATCH") {
        const update = request.postDataJSON() as Record<string, Record<string, unknown>>;
        for (const [section, values] of Object.entries(update)) {
          Object.assign((settings as Record<string, object>)[section] ?? {}, values);
        }
      }
      await b.json(route, request, 200, mockEnvelope(settings));
      return true;
    }

    if (!id && method === "GET") {
      const url = new URL(request.url());
      const search = (url.searchParams.get("search") ?? "").toLowerCase();
      const role = url.searchParams.get("role");
      const items = members
        .filter(
          (m) => !search || `${m.display_name} ${m.user.email}`.toLowerCase().includes(search),
        )
        .filter((m) => !role || m.roles.includes(role))
        .map((m) => present(m, user));
      await b.json(route, request, 200, {
        ...mockEnvelope(items),
        meta: {
          pagination: {
            current_page: 1,
            per_page: 20,
            total: items.length,
            last_page: 1,
            from: items.length ? 1 : null,
            to: items.length || null,
            has_more_pages: false,
          },
        },
      });
      return true;
    }

    if (!id && method === "POST") {
      const body = request.postDataJSON() as { name: string; email: string; role: string };
      if (backend.users.some((u) => u.email === body.email)) {
        await b.json(route, request, 409, mockError("ACCOUNT_EXISTS", "Account exists."));
        return true;
      }
      const created: MockUser = {
        public_id: nextId("01KCE2EDSR"),
        name: body.name,
        email: body.email,
        password: "Temp0raryPassw0rdE2E",
        mustChangePassword: true,
        tenants: [{ ...TENANTS.alpha, roles: [body.role as "tutor" | "tenant_owner"] }],
      };
      backend.users.push(created);
      const member: Member = {
        membership_public_id: nextId("01KCE2EMEM"),
        user: created,
        roles: [body.role],
        active: true,
        display_name: body.name,
        contact_phone: null,
        bio: null,
      };
      members.push(member);
      await b.json(
        route,
        request,
        201,
        mockEnvelope({ user: present(member, user), temporary_password: created.password }),
      );
      return true;
    }

    const member = members.find((m) => m.membership_public_id === id);
    if (!member) {
      await b.json(route, request, 404, mockError("NOT_FOUND", "Resource not found."));
      return true;
    }

    if (action === "disable" || action === "enable") {
      if (member.user === user) {
        await b.json(route, request, 409, mockError("SELF_DISABLE_NOT_ALLOWED", "Not allowed."));
        return true;
      }
      member.active = action === "enable";
      member.user.tenants = member.active
        ? [{ ...TENANTS.alpha, roles: member.roles as never }]
        : [];
    }

    await b.json(route, request, 200, mockEnvelope(present(member, user)));
    return true;
  });
}
