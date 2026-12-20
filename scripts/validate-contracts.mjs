import { createRequire } from "node:module";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";

const require = createRequire(resolve("packages/money/package.json"));
const Ajv2020 = require("ajv/dist/2020.js").default;
const addFormats = require("ajv-formats").default;

const root = process.cwd();
const syncSchema = JSON.parse(readFileSync(resolve(root, "contracts/sync-v1.schema.json"), "utf8"));
const vectorSchema = JSON.parse(
  readFileSync(resolve(root, "contracts/money-vectors.schema.json"), "utf8"),
);
const vectors = JSON.parse(readFileSync(resolve(root, "contracts/money-vectors.json"), "utf8"));

const requiredEnvelopeFields = [
  "schemaVersion",
  "eventId",
  "idempotencyKey",
  "tenantId",
  "branchId",
  "type",
  "occurredAt",
  "payload",
];

function fail(message) {
  console.error(`contract validation failed: ${message}`);
  process.exit(1);
}

if (syncSchema.$schema !== "https://json-schema.org/draft/2020-12/schema") {
  fail("sync schema is not JSON Schema draft 2020-12");
}

if (syncSchema.additionalProperties !== false) {
  fail("sync schema must set additionalProperties to false");
}

for (const field of requiredEnvelopeFields) {
  if (!syncSchema.required?.includes(field)) {
    fail(`sync schema is missing required field ${field}`);
  }
}

const ajv = new Ajv2020({ allErrors: true, strict: true });
addFormats(ajv);

let validateSync;
let validateVectors;
try {
  validateSync = ajv.compile(syncSchema);
  validateVectors = ajv.compile(vectorSchema);
} catch (error) {
  fail(error instanceof Error ? error.message : "schema compile failed");
}

const validEnvelope = {
  schemaVersion: 1,
  eventId: "018f3b2a-7c3a-7abc-8def-0123456789ab",
  idempotencyKey: "local-envelope-1",
  tenantId: "11111111-1111-4111-8111-111111111111",
  branchId: "22222222-2222-4222-8222-222222222222",
  type: "sync.placeholder",
  occurredAt: "2026-12-09T00:00:00.000Z",
  payload: { note: "skeleton" },
};

if (!validateSync(validEnvelope)) {
  fail(`valid envelope was rejected: ${ajv.errorsText(validateSync.errors)}`);
}

const version4Envelope = {
  ...validEnvelope,
  eventId: "018f3b2a-7c3a-4abc-8def-0123456789ab",
};

if (validateSync(version4Envelope)) {
  fail("UUID version 4 eventId was accepted");
}

if (!validateVectors(vectors)) {
  fail(`money vectors were rejected: ${ajv.errorsText(validateVectors.errors)}`);
}

for (const [group, cases] of Object.entries(vectors)) {
  if (!Array.isArray(cases)) {
    fail(`${group} is not an array`);
  }

  cases.forEach((item, index) => {
    const hasExpected = Object.hasOwn(item, "expected");
    const hasError = Object.hasOwn(item, "error");
    if (hasExpected === hasError) {
      fail(`${group}[${index}] must set exactly one of expected or error`);
    }
  });
}

console.log("contract validation passed");
console.log("ok sync schema draft 2020-12");
console.log("ok valid sync envelope");
console.log("ok rejected uuid version 4");
console.log("ok money vectors");
