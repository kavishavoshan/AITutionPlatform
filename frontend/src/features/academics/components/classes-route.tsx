"use client";

import { useParams } from "next/navigation";

import { ClassesPage } from "@/features/academics/components/classes-page";
import { MyClassesPage } from "@/features/academics/components/my-classes-page";

/**
 * /classes serves staff (class management or assigned classes) and students
 * (their own classes). The module gate has already checked the workspace's
 * permission; the backend scopes every request again.
 */
export function ClassesRoute() {
  const params = useParams<{ workspace: string }>();

  return params.workspace === "student" ? <MyClassesPage /> : <ClassesPage />;
}
