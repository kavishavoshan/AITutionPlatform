import { beforeEach, describe, expect, it, vi } from "vitest";

import {
  classFormSchema,
  importPreviewSchema,
  registerStudentFormSchema,
  studentSchema,
  subjectFormSchema,
} from "@/lib/academics/schemas";
import { apiClient } from "@/lib/api-client";
import { downloadFile, escapeCsvCell, toCsv } from "@/lib/csv";
import { getTenantAdminErrorMessage } from "@/lib/tenant-admin/error-messages";
import { ApiError } from "@/lib/api/api-error";
import {
  endEnrollment,
  enrollStudents,
  getMyClasses,
  listClasses,
  setClassTutor,
} from "@/services/tenant/classes-service";
import {
  executeStudentImport,
  listStudents,
  registerStudent,
  updateStudent,
} from "@/services/tenant/students-service";

import { successEnvelope } from "../../helpers/auth-fixtures";
import { makeClass, makeStudent } from "../../helpers/academic-fixtures";
import { pagination } from "../../helpers/tenant-admin-fixtures";

vi.mock("@/lib/api-client", () => ({
  apiClient: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

const http = vi.mocked(apiClient);

function paginated<T>(items: T[]) {
  return { ...successEnvelope(items), meta: { pagination: pagination(items.length) } };
}

beforeEach(() => {
  vi.resetAllMocks();
});

describe("CSV export safety", () => {
  it("neutralizes spreadsheet formulas", () => {
    for (const value of ["=1+1", "+SUM(A1)", "-2+3", "@cmd", "\tx", "\rx"]) {
      expect(escapeCsvCell(value).replace(/^"/, "")).toMatch(/^'/);
    }
  });

  it("quotes separators, quotes and line breaks", () => {
    expect(escapeCsvCell('a,"b"')).toBe('"a,""b"""');
    expect(escapeCsvCell("line\nbreak")).toBe('"line\nbreak"');
    expect(escapeCsvCell(null)).toBe("");
    expect(escapeCsvCell("නිමල්")).toBe("නිමල්");
  });

  it("downloads generated content without leaving object URLs or links behind", () => {
    const create = vi.fn(() => "blob:report");
    const revoke = vi.fn();
    Object.assign(URL, { createObjectURL: create, revokeObjectURL: revoke });
    const click = vi
      .spyOn(HTMLAnchorElement.prototype, "click")
      .mockImplementation(() => undefined);

    downloadFile("a,b\r\n", "report.csv");

    expect(create).toHaveBeenCalledWith(expect.any(Blob));
    expect(click).toHaveBeenCalledTimes(1);
    expect(revoke).toHaveBeenCalledWith("blob:report");
    expect(document.querySelector("a[download]")).toBeNull();
    click.mockRestore();
  });

  it("writes a UTF-8 BOM and CRLF rows", () => {
    expect(
      toCsv([
        ["a", "b"],
        ["=x", 1],
      ]),
    ).toBe("﻿a,b\r\n'=x,1\r\n");
  });
});

describe("Academic schemas", () => {
  it("accepts the backend student shape and rejects unexpected values", () => {
    expect(studentSchema.parse(makeStudent()).visibility).toBe("full");
    expect(() => studentSchema.parse({ ...makeStudent(), status: "deleted" })).toThrow();
    expect(() => studentSchema.parse({ ...makeStudent(), public_id: "1" })).toThrow();
  });

  it("validates registration input like the backend", () => {
    const valid = {
      name: " Nimal ",
      email: "nimal@example.test",
      student_code: "",
      contact_phone: "",
      guardian_contact: "",
      academic_level: "",
      admitted_on: "",
    };

    expect(registerStudentFormSchema.parse(valid).name).toBe("Nimal");
    expect(registerStudentFormSchema.safeParse({ ...valid, email: "bad" }).success).toBe(false);
    expect(registerStudentFormSchema.safeParse({ ...valid, student_code: "=1+1" }).success).toBe(
      false,
    );
    expect(registerStudentFormSchema.safeParse({ ...valid, contact_phone: "abc" }).success).toBe(
      false,
    );
    expect(
      registerStudentFormSchema.safeParse({ ...valid, admitted_on: "05/01/2027" }).success,
    ).toBe(false);
  });

  it("validates subjects and classes", () => {
    expect(subjectFormSchema.safeParse({ code: "", name: "Maths", description: "" }).success).toBe(
      false,
    );
    const klass = {
      subject_id: "01KCSVBJECT000000000000001",
      code: "G10",
      name: "Grade 10",
      academic_year: 2027,
      grade_level: "",
      description: "",
      tutor_membership_id: "",
    };
    expect(classFormSchema.safeParse(klass).success).toBe(true);
    expect(classFormSchema.safeParse({ ...klass, academic_year: 1999 }).success).toBe(false);
    expect(classFormSchema.safeParse({ ...klass, academic_year: Number.NaN }).success).toBe(false);
    expect(classFormSchema.safeParse({ ...klass, subject_id: "" }).success).toBe(false);
  });

  it("parses import previews", () => {
    const preview = importPreviewSchema.parse({
      summary: { total: 1, valid: 0, invalid: 1 },
      rows: [
        {
          row: 2,
          status: "invalid",
          name: "A",
          email: "a@example.test",
          student_code: null,
          errors: [{ field: "email", code: "ACCOUNT_EXISTS", message: "Exists." }],
        },
      ],
    });
    expect(preview.rows[0]?.errors[0]?.code).toBe("ACCOUNT_EXISTS");
  });

  it("maps academic error codes to localized messages", () => {
    const error = new ApiError("Taken.", { code: "STUDENT_CODE_TAKEN", status: 409 });
    expect(getTenantAdminErrorMessage(error).key).toBe("academics.errors.studentCodeTaken");
    expect(
      getTenantAdminErrorMessage(new ApiError("x", { code: "IDEMPOTENCY_KEY_REUSED", status: 409 }))
        .key,
    ).toBe("academics.import.errors.keyReused");
  });
});

describe("Academic services", () => {
  it("lists students with only the active filters", async () => {
    http.get.mockResolvedValue({ data: paginated([makeStudent()]) });

    await listStudents(
      "alpha-tuition",
      { search: " nim ", status: "all", page: 2, notInClassId: "01KCKA5500000000000000001A" },
      20,
    );

    expect(http.get).toHaveBeenCalledWith("/tenants/alpha-tuition/students", {
      params: { page: 2, per_page: 20, search: "nim", not_in_class: "01KCKA5500000000000000001A" },
      signal: undefined,
    });
  });

  it("sends optional registration fields as null and never a password or tenant", async () => {
    http.post.mockResolvedValue({
      data: successEnvelope({ student: makeStudent(), temporary_password: "Temp-Password-1234" }),
    });

    await registerStudent("alpha-tuition", {
      name: "Nimal",
      email: "nimal@example.test",
      student_code: "",
      contact_phone: "",
      guardian_contact: "",
      academic_level: "Grade 10",
      admitted_on: "",
    });

    const body = http.post.mock.calls[0]?.[1] as Record<string, unknown>;
    expect(body).toEqual({
      name: "Nimal",
      email: "nimal@example.test",
      student_code: null,
      contact_phone: null,
      guardian_contact: null,
      academic_level: "Grade 10",
      admitted_on: null,
    });
    expect(body).not.toHaveProperty("password");
    expect(body).not.toHaveProperty("tenant_id");
  });

  it("never clears a student code on update", async () => {
    http.patch.mockResolvedValue({ data: successEnvelope(makeStudent()) });

    await updateStudent("alpha-tuition", "01KCSTVDENT000000000000001", {
      display_name: "Nimal",
      student_code: "  ",
      contact_phone: "",
      guardian_contact: "",
      academic_level: "",
      admitted_on: "",
    });

    expect(http.patch.mock.calls[0]?.[1]).not.toHaveProperty("student_code");
  });

  it("sends the import idempotency key as a header", async () => {
    http.post.mockResolvedValue({
      data: successEnvelope({
        import: {
          public_id: "01KCSTVDENT000000000000001",
          total_rows: 0,
          created_count: 0,
          failed_count: 0,
          completed_at: "2027-01-05T00:00:00+00:00",
        },
        students: [],
      }),
    });
    const file = new File(["name,email\n"], "students.csv", { type: "text/csv" });

    await executeStudentImport("alpha-tuition", file, "key-1234567890abcdef");

    expect(http.post).toHaveBeenCalledWith(
      "/tenants/alpha-tuition/students/import",
      expect.any(FormData),
      { headers: { "Idempotency-Key": "key-1234567890abcdef" } },
    );
  });

  it("uses the class endpoints", async () => {
    const klass = makeClass();
    http.get.mockResolvedValue({ data: paginated([klass]) });
    await listClasses(
      "alpha-tuition",
      { search: "", status: "active", subjectId: "", page: 1 },
      20,
    );
    expect(http.get).toHaveBeenCalledWith("/tenants/alpha-tuition/classes", {
      params: { page: 1, per_page: 20, status: "active" },
      signal: undefined,
    });

    http.put.mockResolvedValue({ data: successEnvelope(klass) });
    http.delete.mockResolvedValue({ data: successEnvelope({ ...klass, tutor: null }) });
    await setClassTutor("alpha-tuition", klass.public_id, "01KCMEMBERX000000000000099");
    await setClassTutor("alpha-tuition", klass.public_id, null);
    expect(http.put).toHaveBeenCalledWith(
      `/tenants/alpha-tuition/classes/${klass.public_id}/tutor`,
      {
        tutor_membership_id: "01KCMEMBERX000000000000099",
      },
    );
    expect(http.delete).toHaveBeenCalledWith(
      `/tenants/alpha-tuition/classes/${klass.public_id}/tutor`,
    );

    http.post.mockResolvedValue({
      data: successEnvelope({ enrolled_count: 1, already_enrolled_count: 0, class: klass }),
    });
    await enrollStudents("alpha-tuition", klass.public_id, ["01KCSTVDENT000000000000001"]);
    expect(http.post).toHaveBeenLastCalledWith(
      `/tenants/alpha-tuition/classes/${klass.public_id}/students`,
      { student_ids: ["01KCSTVDENT000000000000001"] },
    );

    http.post.mockResolvedValue({ data: successEnvelope(klass) });
    await endEnrollment("alpha-tuition", klass.public_id, "01KCSTVDENT000000000000001", " moved ");
    expect(http.post).toHaveBeenLastCalledWith(
      `/tenants/alpha-tuition/classes/${klass.public_id}/students/01KCSTVDENT000000000000001/end`,
      { reason: "moved" },
    );
  });

  it("rejects malformed responses", async () => {
    http.get.mockResolvedValue({ data: successEnvelope({ student: {}, enrollments: "x" }) });

    await expect(getMyClasses("alpha-tuition")).rejects.toThrow();
  });
});
