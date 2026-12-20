import moneyVectors from "../../../contracts/money-vectors.json" with { type: "json" };
import { describe, expect, it } from "vitest";
import {
  MoneyError,
  calculateLineTotal,
  calculatePercentage,
  calculateTax,
  formatMoney,
  mulDivHalfUp,
} from "./index.js";

type Outcome = {
  expected?: string;
  error?: string;
};

type MulDivCase = Outcome & {
  numerator: string;
  multiplier: string;
  divisor: string;
};

type PercentageCase = Outcome & {
  minor: string;
  basisPoints: string;
};

type LineCase = Outcome & {
  unitMinor: string;
  quantity: string;
};

type TaxCase = Outcome & {
  netMinor: string;
  rateBasisPoints: string;
};

type FormatCase = Outcome & {
  minor: string;
  currency: string;
};

type MoneyVectors = {
  mulDivHalfUp: MulDivCase[];
  calculatePercentage: PercentageCase[];
  calculateLineTotal: LineCase[];
  calculateTax: TaxCase[];
  formatMoney: FormatCase[];
};

const vectors: MoneyVectors = moneyVectors;

function expectOutcome(run: () => bigint | string, outcome: Outcome): void {
  if (outcome.error !== undefined) {
    expect(outcome.expected).toBeUndefined();
    expect(run).toThrow(MoneyError);
    try {
      run();
    } catch (error) {
      expect(error).toBeInstanceOf(MoneyError);
      expect((error as MoneyError).code).toBe(outcome.error);
    }
    return;
  }

  expect(run()).toBe(
    typeof outcome.expected === "string" && /^-?[0-9]+$/.test(outcome.expected)
      ? BigInt(outcome.expected)
      : outcome.expected,
  );
}

describe("money vectors", () => {
  it("rounds half away from zero and enforces the int64 range", () => {
    for (const item of vectors.mulDivHalfUp) {
      expectOutcome(
        () => mulDivHalfUp(BigInt(item.numerator), BigInt(item.multiplier), BigInt(item.divisor)),
        item,
      );
    }
  });

  it("calculates basis-point percentages", () => {
    for (const item of vectors.calculatePercentage) {
      expectOutcome(
        () => calculatePercentage(BigInt(item.minor), BigInt(item.basisPoints)),
        item,
      );
    }
  });

  it("calculates line totals", () => {
    for (const item of vectors.calculateLineTotal) {
      expectOutcome(
        () => calculateLineTotal(BigInt(item.unitMinor), BigInt(item.quantity)),
        item,
      );
    }
  });

  it("calculates exclusive tax", () => {
    for (const item of vectors.calculateTax) {
      expectOutcome(
        () => calculateTax(BigInt(item.netMinor), BigInt(item.rateBasisPoints)),
        item,
      );
    }
  });

  it("formats currency minor units without floating point", () => {
    for (const item of vectors.formatMoney) {
      expectOutcome(() => formatMoney(BigInt(item.minor), item.currency), item);
    }
  });
});
