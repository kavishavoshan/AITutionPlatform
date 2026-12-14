import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { LoginPage } from "@/features/auth/components/login-page";
import { ApiError } from "@/lib/api/api-error";
import * as authService from "@/services/auth/auth-service";

import { REQUEST_ID, TENANT_A, TENANT_B, makeUser } from "../../helpers/auth-fixtures";
import { navigation, resetNavigation, setLocation } from "../../helpers/navigation-mock";
import {
  createTestQueryClient,
  renderWithProviders,
  resetTestLocale,
  setTestLocale,
} from "../../helpers/render";

vi.mock(
  "next/navigation",
  async () => (await import("../../helpers/navigation-mock")).navigationModule,
);
vi.mock("@/services/auth/auth-service");

const service = vi.mocked(authService);

function renderLogin(search = "") {
  setLocation("/login", search);
  return renderWithProviders(
    <LoginPage />,
    createTestQueryClient({ status: "unauthenticated", reason: null }),
  );
}

async function submit(email: string, password: string) {
  const user = userEvent.setup();
  await user.type(screen.getByLabelText("Email address"), email);
  await user.type(screen.getByLabelText("Password"), password);
  await user.click(screen.getByRole("button", { name: "Sign in" }));
  return user;
}

beforeEach(() => {
  vi.resetAllMocks();
  resetNavigation();
  resetTestLocale();
  service.initializeCsrfProtection.mockResolvedValue();
});

afterEach(() => {
  resetTestLocale();
});

describe("Login page", () => {
  it("renders an accessible form with autocomplete attributes", () => {
    renderLogin();

    const email = screen.getByLabelText("Email address");
    const password = screen.getByLabelText("Password");

    expect(screen.getByRole("heading", { name: "Sign in" })).toBeInTheDocument();
    expect(email).toHaveAttribute("type", "email");
    expect(email).toHaveAttribute("autocomplete", "username");
    expect(password).toHaveAttribute("type", "password");
    expect(password).toHaveAttribute("autocomplete", "current-password");
    // No registration, social login or password reset links.
    expect(screen.queryByRole("link", { name: /register|sign up|forgot|google/i })).toBeNull();
  });

  it("toggles password visibility", async () => {
    const user = userEvent.setup();
    renderLogin();

    const toggle = screen.getByRole("button", { name: "Show password" });
    await user.click(toggle);

    expect(screen.getByLabelText("Password")).toHaveAttribute("type", "text");
    expect(screen.getByRole("button", { name: "Hide password" })).toHaveAttribute(
      "aria-pressed",
      "true",
    );
  });

  it("shows field validation errors without calling the API", async () => {
    const user = userEvent.setup();
    renderLogin();

    await user.click(screen.getByRole("button", { name: "Sign in" }));

    expect(await screen.findByText("Enter your email address.")).toBeInTheDocument();
    expect(screen.getByText("Enter your password.")).toBeInTheDocument();
    expect(screen.getByLabelText("Email address")).toHaveAttribute("aria-invalid", "true");
    expect(service.initializeCsrfProtection).not.toHaveBeenCalled();
    expect(service.login).not.toHaveBeenCalled();
  });

  it("validates email format", async () => {
    renderLogin();

    await submit("not-an-email", "secret");

    expect(await screen.findByText("Enter a valid email address.")).toBeInTheDocument();
  });

  it("disables submission while authenticating", async () => {
    service.login.mockReturnValue(new Promise(() => undefined));
    renderLogin();

    await submit("nimal@example.com", "secret");

    const button = await screen.findByRole("button", { name: "Signing in..." });
    expect(button).toBeDisabled();
    expect(screen.getByLabelText("Email address")).toBeDisabled();
    expect(service.login).toHaveBeenCalledTimes(1);
  });

  it("shows invalid credential feedback and clears the password", async () => {
    service.login.mockRejectedValue(
      new ApiError("Validation failed.", {
        status: 422,
        code: "VALIDATION_ERROR",
        fields: { email: ["The provided credentials are invalid."] },
      }),
    );
    service.getCurrentUser.mockRejectedValue(
      new ApiError("x", { status: 401, code: "UNAUTHENTICATED" }),
    );
    renderLogin();

    await submit("nimal@example.com", "wrong");

    expect(
      await screen.findByText("The email address or password is incorrect."),
    ).toBeInTheDocument();
    expect(screen.getByLabelText("Password")).toHaveValue("");
  });

  it("shows rate-limit feedback with the retry delay", async () => {
    service.login.mockRejectedValue(
      new ApiError("Too many requests.", {
        status: 429,
        code: "RATE_LIMIT_EXCEEDED",
        retryAfter: 37,
      }),
    );
    renderLogin();

    await submit("nimal@example.com", "secret");

    expect(
      await screen.findByText("Too many attempts. Please try again in 37 seconds."),
    ).toBeInTheDocument();
  });

  it("shows network failure feedback", async () => {
    service.initializeCsrfProtection.mockRejectedValue(
      new ApiError("Unable to connect.", { code: "NETWORK_ERROR" }),
    );
    renderLogin();

    await submit("nimal@example.com", "secret");

    expect(
      await screen.findByText(
        "Unable to connect to the server. Check your connection and try again.",
      ),
    ).toBeInTheDocument();
  });

  it("shows CSRF/session expiry feedback for HTTP 419", async () => {
    service.login.mockRejectedValue(
      new ApiError("Session expired.", { status: 419, code: "SESSION_EXPIRED" }),
    );
    renderLogin();

    await submit("nimal@example.com", "secret");

    expect(
      await screen.findByText("Your sign-in session expired. Please try again."),
    ).toBeInTheDocument();
  });

  it("shows server errors with the request identifier", async () => {
    service.login.mockRejectedValue(
      new ApiError("Server error.", {
        status: 500,
        code: "INTERNAL_SERVER_ERROR",
        requestId: REQUEST_ID,
      }),
    );
    renderLogin();

    await submit("nimal@example.com", "secret");

    expect(await screen.findByText(new RegExp(REQUEST_ID))).toBeInTheDocument();
  });

  it("shows the session expiration notice", () => {
    renderLogin("reason=expired");

    expect(
      screen.getByText("Your session has expired. Please sign in again to continue."),
    ).toBeInTheDocument();
  });

  it("redirects to a safe return URL after sign-in", async () => {
    service.login.mockResolvedValue(makeUser({ tenants: [TENANT_A, TENANT_B] }));
    renderLogin("returnTo=%2Ft%2Fbeta-academy%2Ftutor");

    await submit("nimal@example.com", "secret");

    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/t/beta-academy/tutor"),
    );
    expect(navigation.router.replace).toHaveBeenCalledTimes(1);
  });

  it("ignores unsafe return URLs", async () => {
    service.login.mockResolvedValue(makeUser({ tenants: [TENANT_A] }));
    renderLogin("returnTo=https%3A%2F%2Fevil.example");

    await submit("nimal@example.com", "secret");

    await waitFor(() => expect(navigation.router.replace).toHaveBeenCalledWith("/t/alpha-tuition"));
  });

  it("sends users with multiple tenants to workspace selection", async () => {
    service.login.mockResolvedValue(makeUser({ tenants: [TENANT_A, TENANT_B] }));
    renderLogin();

    await submit("nimal@example.com", "secret");

    await waitFor(() => expect(navigation.router.replace).toHaveBeenCalledWith("/workspaces"));
  });

  it("redirects already authenticated users away from the form", async () => {
    setLocation("/login");
    renderWithProviders(
      <LoginPage />,
      createTestQueryClient({ status: "authenticated", user: makeUser() }),
    );

    expect(screen.queryByLabelText("Email address")).toBeNull();
    await waitFor(() => expect(navigation.router.replace).toHaveBeenCalledWith("/t/alpha-tuition"));
  });

  it("renders in Sinhala, including validation messages", async () => {
    setTestLocale("si");
    const user = userEvent.setup();
    renderLogin();

    expect(screen.getByRole("heading", { name: "පිවිසෙන්න" })).toBeInTheDocument();
    expect(screen.getByLabelText("විද්‍යුත් තැපැල් ලිපිනය")).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "පිවිසෙන්න" }));

    expect(await screen.findByText("ඔබගේ විද්‍යුත් තැපැල් ලිපිනය ඇතුළත් කරන්න.")).toBeInTheDocument();
  });
});
