/**
 * The smallest and the largest value of a series, null for an empty one.
 * Math.min(...series) hands over every sample as an argument of one call, and
 * a browser refuses a call with some hundred thousand of them.
 */
export function extentOf(values: readonly number[]): { min: number; max: number } | null {
  if (values.length === 0) return null;
  let min = values[0];
  let max = values[0];
  for (const v of values) {
    if (v < min) min = v;
    if (v > max) max = v;
  }
  return { min, max };
}
