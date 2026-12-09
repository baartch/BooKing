import { expect, test } from "bun:test";
import { GlobalRegistrator } from "@happy-dom/global-registrator";

if (!GlobalRegistrator.isRegistered) GlobalRegistrator.register();

test("link search query carries the browser time zone", async () => {
  const { buildLinkSearchParams } = await import("../src/link-editor.js");
  const params = buildLinkSearchParams("concert", "show", 7, "America/New_York");

  expect(params.get("q")).toBe("concert");
  expect(params.get("types")).toBe("show");
  expect(params.get("mailbox_id")).toBe("7");
  expect(params.get("timezone")).toBe("America/New_York");
});
