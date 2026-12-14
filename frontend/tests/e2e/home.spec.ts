import { expect, test } from "@playwright/test";

test("application homepage loads successfully", async ({ page }) => {
  const response = await page.goto("/");

  expect(response?.status()).toBe(200);

  await expect(page).toHaveTitle("AI Tuition Platform");

  await expect(page.getByText("Frontend foundation initialized.")).toBeVisible();
});
