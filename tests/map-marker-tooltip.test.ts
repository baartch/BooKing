import { expect, test } from "bun:test";
import { readFileSync } from "node:fs";
import { join } from "node:path";

const mapSource = readFileSync(join(import.meta.dir, "../src/map.ts"), "utf8");

test("venue markers bind their venue name as a text tooltip", () => {
  expect(mapSource).toMatch(/tooltipContent\.textContent\s*=\s*waypoint\.name/);
  expect(mapSource).toMatch(/marker\.bindTooltip\(tooltipContent\)/);
});
