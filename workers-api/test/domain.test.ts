import { describe, expect, it } from "vitest";
import { emelDibenarkan } from "../src/lib/akses";

describe("emelDibenarkan", () => {
  it.each([
    ["ali@moh.gov.my", true],
    ["Ali.Bin.Abu@MOH.GOV.MY", true],
    ["  ali@moh.gov.my ", true],
    ["ali@gmail.com", false],
    ["ali@evil.moh.gov.my", false],
    ["ali@moh.gov.my.evil.com", false],
    ["ali@notmoh.gov.my", false],
    ["@moh.gov.my", false],
    ["a@b@moh.gov.my", false],
    ["", false],
    [null, false],
  ])("hanya domain tepat: %s → %s", (email, jangka) => {
    expect(emelDibenarkan(email, "moh.gov.my")).toBe(jangka);
  });

  it.each([
    ["ali@moh.gov.my", true],
    ["ALI@GMAIL.COM", true],
    ["ali@gmail.com.evil.com", false],
    ["ali@yahoo.com", false],
  ])("beberapa domain: %s → %s", (email, jangka) => {
    expect(emelDibenarkan(email, ["moh.gov.my", "gmail.com"])).toBe(jangka);
  });
});
