import { act, renderHook } from "@testing-library/react";
import { QueryClientProvider } from "@tanstack/react-query";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ActiveTenantProvider } from "@/features/auth/components/active-tenant-provider";
import {
  academicKey,
  useEnrollStudents,
  useStudents,
  useIssueTemporaryPassword,
  useRegisterStudent,
} from "@/hooks/academics/use-academics";
import { advanceSessionGeneration } from "@/lib/auth/session-generation";
import { getPermittedTenantModules } from "@/lib/auth/workspaces";
import * as classesService from "@/services/tenant/classes-service";
import * as studentsService from "@/services/tenant/students-service";
import type { EnrollResult, StudentCredentials } from "@/types/academics";

import { makeClass, makeStudent } from "../../helpers/academic-fixtures";
import { TENANT_A, TENANT_B, makeContext, makeUser } from "../../helpers/auth-fixtures";
import { createTestQueryClient } from "../../helpers/render";

vi.mock("@/services/tenant/students-service");
vi.mock("@/services/tenant/classes-service");

const students = vi.mocked(studentsService);
const USER_ID = makeUser().public_id;
const classes = vi.mocked(classesService);

function setup<T>(hook: () => T) {
  const client = createTestQueryClient({ status: "authenticated", user: makeUser() });
  let context = makeContext(["tenant_owner"], TENANT_A);
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>
      <ActiveTenantProvider context={context}>{children}</ActiveTenantProvider>
    </QueryClientProvider>
  );
  const rendered = renderHook(hook, { wrapper });

  return {
    client,
    ...rendered,
    switchTenant() {
      context = makeContext(["tenant_owner"], TENANT_B);
      rendered.rerender();
    },
  };
}

function deferred<T>() {
  let resolve: (value: T) => void = () => undefined;
  const promise = new Promise<T>((r) => (resolve = r));
  return { promise, resolve };
}

const credentials = (): StudentCredentials => ({
  student: makeStudent(),
  temporary_password: "Late-Temporary-Password-1",
});

beforeEach(() => {
  vi.resetAllMocks();
});

describe("Academic mutations", () => {
  it("register in, and cache under, the tenant they started in", async () => {
    const response = deferred<StudentCredentials>();
    students.registerStudent.mockReturnValue(response.promise);
    const { client, result, switchTenant } = setup(() => useRegisterStudent());
    const created = credentials();

    act(() =>
      result.current.mutate({
        name: "Nimal",
        email: "nimal@example.test",
        student_code: "",
        contact_phone: "",
        guardian_contact: "",
        academic_level: "",
        admitted_on: "",
      }),
    );
    switchTenant();
    await act(async () => response.resolve(created));

    expect(students.registerStudent).toHaveBeenCalledWith("alpha-tuition", expect.anything());
    expect(
      client.getQueryData(
        academicKey(
          { publicId: TENANT_B.public_id, userId: USER_ID },
          "students",
          "detail",
          created.student.public_id,
        ),
      ),
    ).toBeUndefined();
    expect(
      client.getQueryData(
        academicKey(
          { publicId: TENANT_A.public_id, userId: USER_ID },
          "students",
          "detail",
          created.student.public_id,
        ),
      ),
    ).toEqual(created.student);
  });

  it("never deliver a temporary password after the session changed", async () => {
    const response = deferred<StudentCredentials>();
    students.issueTemporaryPassword.mockReturnValue(response.promise);
    const onSuccess = vi.fn();
    const { result, client } = setup(() => useIssueTemporaryPassword("01KCSTVDENT000000000000001"));

    act(() => result.current.mutate(undefined, { onSuccess }));
    advanceSessionGeneration();
    await act(async () => response.resolve(credentials()));

    expect(onSuccess).not.toHaveBeenCalled();
    expect(
      JSON.stringify(
        client
          .getQueryCache()
          .getAll()
          .map((query) => query.state.data),
      ),
    ).not.toContain("Late-Temporary-Password-1");
  });

  it("do not keep credentials in the mutation cache after unmount", async () => {
    students.issueTemporaryPassword.mockResolvedValue(credentials());
    const { result, client, unmount } = setup(() =>
      useIssueTemporaryPassword("01KCSTVDENT000000000000001"),
    );

    await act(async () => result.current.mutate(undefined));
    unmount();
    await act(async () => new Promise((resolve) => setTimeout(resolve, 5)));

    const cached = client
      .getMutationCache()
      .getAll()
      .map((mutation) => mutation.state.data);
    expect(JSON.stringify(cached)).not.toContain("Late-Temporary-Password-1");
  });

  it("enrollment responses for a previous tenant do not update the current one", async () => {
    const response = deferred<EnrollResult>();
    classes.enrollStudents.mockReturnValue(response.promise);
    const klass = makeClass();
    const { client, result, switchTenant } = setup(() => useEnrollStudents(klass.public_id));

    act(() => result.current.mutate(["01KCSTVDENT000000000000001"]));
    switchTenant();
    await act(async () =>
      response.resolve({ enrolled_count: 1, already_enrolled_count: 0, class: klass }),
    );

    expect(classes.enrollStudents).toHaveBeenCalledWith("alpha-tuition", klass.public_id, [
      "01KCSTVDENT000000000000001",
    ]);
    expect(
      client.getQueryData(
        academicKey(
          { publicId: TENANT_B.public_id, userId: USER_ID },
          "classes",
          "detail",
          klass.public_id,
        ),
      ),
    ).toBeUndefined();
  });
});

describe("Academic query keys", () => {
  it("are scoped by tenant and signed-in user", async () => {
    students.listStudents.mockResolvedValue({
      students: [makeStudent()],
      pagination: {
        current_page: 1,
        per_page: 20,
        total: 1,
        last_page: 1,
        from: 1,
        to: 1,
        has_more_pages: false,
      },
    });
    const filters = { search: "", status: "all" as const, page: 1 };
    const { client, result } = setup(() => useStudents(filters));

    await vi.waitFor(() => expect(result.current.isSuccess).toBe(true));

    const keys = client
      .getQueryCache()
      .getAll()
      .map((query) => query.queryKey)
      .filter((key) => key[0] === "tenant");
    expect(keys).toEqual([
      academicKey({ publicId: TENANT_A.public_id, userId: USER_ID }, "students", "list", filters),
    ]);
    expect(keys[0]).toContain(USER_ID);
  });
});

describe("Academic navigation", () => {
  const slugs = (
    roles: Parameters<typeof makeContext>[0],
    workspace: "owner" | "tutor" | "student",
  ) => getPermittedTenantModules(makeContext(roles), workspace).map((module) => module.slug);

  it("shows subjects only to academic administrators", () => {
    expect(slugs(["tenant_owner"], "owner")).toEqual(
      expect.arrayContaining(["students", "subjects", "classes"]),
    );
    expect(slugs(["tutor"], "tutor")).toEqual(expect.arrayContaining(["students", "classes"]));
    expect(slugs(["tutor"], "tutor")).not.toContain("subjects");
  });

  it("gives students their own classes", () => {
    expect(slugs(["student"], "student")).toContain("classes");
    expect(slugs(["student"], "student")).not.toContain("students");
  });
});
