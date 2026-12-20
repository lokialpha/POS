const INT64_MIN = -9223372036854775808n;
const INT64_MAX = 9223372036854775807n;
const BASIS_POINT_SCALE = 10_000n;

const CURRENCY_EXPONENTS = {
  USD: 2,
  JPY: 0,
  KWD: 3,
} as const;

export type SupportedCurrency = keyof typeof CURRENCY_EXPONENTS;

export type MoneyErrorCode =
  | "DIVISION_BY_ZERO"
  | "OVERFLOW"
  | "NEGATIVE_RATE"
  | "NEGATIVE_QUANTITY"
  | "UNKNOWN_CURRENCY";

export class MoneyError extends Error {
  readonly code: MoneyErrorCode;

  constructor(code: MoneyErrorCode, message: string) {
    super(message);
    this.name = "MoneyError";
    this.code = code;
  }
}

function assertInt64(value: bigint): void {
  if (value < INT64_MIN || value > INT64_MAX) {
    throw new MoneyError("OVERFLOW", "Result is outside the signed 64-bit integer range.");
  }
}

export function mulDivHalfUp(numerator: bigint, multiplier: bigint, divisor: bigint): bigint {
  if (divisor <= 0n) {
    throw new MoneyError("DIVISION_BY_ZERO", "Divisor must be greater than zero.");
  }

  const product = numerator * multiplier;
  const negative = product < 0n;
  const absolute = negative ? -product : product;
  const rounded = (absolute + divisor / 2n) / divisor;
  const result = negative ? -rounded : rounded;
  assertInt64(result);
  return result;
}

export function calculatePercentage(minor: bigint, basisPoints: bigint): bigint {
  if (basisPoints < 0n) {
    throw new MoneyError("NEGATIVE_RATE", "Basis points must be zero or positive.");
  }

  return mulDivHalfUp(minor, basisPoints, BASIS_POINT_SCALE);
}

export function calculateLineTotal(unitMinor: bigint, quantity: bigint): bigint {
  if (quantity < 0n) {
    throw new MoneyError("NEGATIVE_QUANTITY", "Quantity must be zero or positive.");
  }

  return mulDivHalfUp(unitMinor, quantity, 1n);
}

export function calculateTax(netMinor: bigint, rateBasisPoints: bigint): bigint {
  return calculatePercentage(netMinor, rateBasisPoints);
}

function groupThousands(digits: string): string {
  return digits.replace(/\B(?=(\d{3})+(?!\d))/g, ",");
}

export function formatMoney(minor: bigint, currency: string): string {
  if (!(currency in CURRENCY_EXPONENTS)) {
    throw new MoneyError("UNKNOWN_CURRENCY", "Currency is not supported.");
  }

  const exponent = CURRENCY_EXPONENTS[currency as SupportedCurrency];
  const negative = minor < 0n;
  const absolute = negative ? -minor : minor;
  const scale = 10n ** BigInt(exponent);
  const whole = absolute / scale;
  const fraction = absolute % scale;
  const wholeText = groupThousands(whole.toString());
  const amount =
    exponent === 0
      ? wholeText
      : `${wholeText}.${fraction.toString().padStart(exponent, "0")}`;

  return `${negative ? "-" : ""}${currency} ${amount}`;
}
