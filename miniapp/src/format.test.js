import test from "node:test";
import assert from "node:assert/strict";
import { daysLeft, formatDate, normalizePhone } from "./format.js";

test("normalizePhone strips +84 and separators", () => {
  assert.equal(normalizePhone("+84 984 496 260"), "0984496260");
  assert.equal(normalizePhone("0984.496.260"), "0984496260");
  assert.equal(normalizePhone("84984496260"), "0984496260");
});

test("formatDate converts ISO to dd/mm/yyyy", () => {
  assert.equal(formatDate("2026-12-31"), "31/12/2026");
  assert.equal(formatDate(""), "");
  assert.equal(formatDate("31/12/2026"), "");
});

test("daysLeft handles future and past dates", () => {
  assert.ok(daysLeft("2999-01-01") > 0);
  assert.ok(daysLeft("2000-01-01") < 0);
  assert.equal(daysLeft(""), null);
});
