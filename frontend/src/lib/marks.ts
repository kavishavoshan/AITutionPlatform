/**
 * Exact mark arithmetic in the browser. Marks travel as canonical decimal
 * strings ("2", "1.5", "0.25") with at most three decimals, matching the
 * backend DECIMAL(9,3) columns. Values are converted to integer thousandths
 * for comparison and totals, so nothing is rounded or affected by binary
 * floating point. The backend remains the authority.
 */
export const MARK_PATTERN = /^(0|[1-9][0-9]{0,5})(\.[0-9]{1,3})?$/;

export function isMark(value: string): boolean {
  return MARK_PATTERN.test(value);
}

export function isPositiveMark(value: string): boolean {
  return isMark(value) && toThousandths(value) > 0;
}

/** "1.25" -> 1250. Assumes a valid mark. */
export function toThousandths(value: string): number {
  const [whole = "0", fraction = ""] = value.split(".");
  return Number(whole) * 1000 + Number(fraction.padEnd(3, "0"));
}

/** 1250 -> "1.25". */
export function fromThousandths(value: number): string {
  const whole = Math.floor(value / 1000);
  const fraction = String(value % 1000)
    .padStart(3, "0")
    .replace(/0+$/, "");
  return fraction === "" ? String(whole) : `${whole}.${fraction}`;
}

export function sumMarks(values: readonly string[]): string {
  return fromThousandths(
    values.filter(isMark).reduce((total, value) => total + toThousandths(value), 0),
  );
}

export function compareMarks(left: string, right: string): number {
  return toThousandths(left) - toThousandths(right);
}
