import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";

import { Button } from "@/components/ui/button";

describe("Button component", () => {
  it("renders its label", () => {
    render(<Button>Submit paper</Button>);

    expect(screen.getByRole("button", { name: "Submit paper" })).toBeInTheDocument();
  });

  it("supports the disabled state", () => {
    render(<Button disabled>Submit paper</Button>);

    expect(screen.getByRole("button", { name: "Submit paper" })).toBeDisabled();
  });
});
