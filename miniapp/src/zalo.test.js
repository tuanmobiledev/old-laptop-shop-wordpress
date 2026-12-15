import test from "node:test";
import assert from "node:assert/strict";
import { normalizeZaloPhone } from "./zalo.js";

test("normalizeZaloPhone converts +84 and separators", () => {
  assert.equal(normalizeZaloPhone("+84984496260"), "0984496260");
  assert.equal(normalizeZaloPhone("84984496260"), "0984496260");
  assert.equal(normalizeZaloPhone("0984 496 260"), "0984496260");
  assert.equal(normalizeZaloPhone(""), "");
});
