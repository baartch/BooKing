import { beforeEach, describe, expect, test } from "bun:test";
import { GlobalRegistrator } from "@happy-dom/global-registrator";

if (!GlobalRegistrator.isRegistered) GlobalRegistrator.register();

const buildForm = (attributes = ""): HTMLFormElement => {
  document.body.innerHTML = `<form data-show-datetime-form ${attributes}>
    <label><input type="checkbox" data-show-all-day checked>All day</label>
    <div data-show-start-fields>
      <input type="date" name="show_date" data-show-start-date>
      <input type="time" name="show_start_time" data-show-start-time>
    </div>
    <div data-show-end-fields>
      <input type="date" name="show_end_date" data-show-end-date>
      <input type="time" name="show_end_time" data-show-end-time>
    </div>
    <input type="hidden" name="browser_timezone" data-browser-timezone>
    <span data-show-timezone-label></span>
    <p data-show-datetime-error></p>
    <button type="submit">Save</button>
  </form>`;
  return document.querySelector<HTMLFormElement>("[data-show-datetime-form]")!;
};

describe("show datetime form", () => {
  beforeEach(() => {
    document.body.innerHTML = "";
  });

  test("detects the browser zone and displays an existing UTC show in local fields", async () => {
    const { initShowDateTimeForms } = await import("../src/show-datetime.js");
    const form = buildForm('data-show-start-utc="2027-05-10 16:00:00" data-show-end-utc="2027-05-10 18:00:00"');
    initShowDateTimeForms();

    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    expect((form.querySelector("[data-browser-timezone]") as HTMLInputElement).value).toBe(zone);
    expect(form.querySelector("[data-show-timezone-label]")?.textContent).toContain(zone);
    expect((form.querySelector("[data-show-all-day]") as HTMLInputElement).checked).toBe(false);
    expect((form.querySelector("[data-show-start-time]") as HTMLInputElement).value).not.toBe("");
    expect((form.querySelector("[data-show-end-time]") as HTMLInputElement).value).not.toBe("");
  });

  test("hides and disables timed fields for all-day shows", async () => {
    const { initShowDateTimeForms } = await import("../src/show-datetime.js");
    const form = buildForm();
    initShowDateTimeForms();

    const startTime = form.querySelector<HTMLInputElement>("[data-show-start-time]")!;
    expect(startTime.disabled).toBe(true);
    expect(form.querySelector("[data-show-end-fields]")?.classList.contains("is-hidden")).toBe(true);

    (form.querySelector("[data-show-all-day]") as HTMLInputElement).checked = false;
    form.querySelector<HTMLInputElement>("[data-show-all-day]")!.dispatchEvent(new Event("change", { bubbles: true }));
    expect(startTime.disabled).toBe(false);
    expect(form.querySelector("[data-show-end-fields]")?.classList.contains("is-hidden")).toBe(false);
  });

  test("blocks timed submission without a detected zone but permits all-day submission", async () => {
    const { initShowDateTimeForms } = await import("../src/show-datetime.js");
    const form = buildForm();
    initShowDateTimeForms(document, () => "");
    const zone = form.querySelector<HTMLInputElement>("[data-browser-timezone]")!;
    const allDay = form.querySelector<HTMLInputElement>("[data-show-all-day]")!;
    const startTime = form.querySelector<HTMLInputElement>("[data-show-start-time]")!;
    let prevented = false;
    form.addEventListener("submit", (event) => { if (event.defaultPrevented) prevented = true; });

    allDay.checked = false;
    allDay.dispatchEvent(new Event("change", { bubbles: true }));
    zone.value = "";
    form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
    expect(prevented).toBe(true);
    expect(form.querySelector("[data-show-datetime-error]")?.textContent).toContain("time zone");

    prevented = false;
    allDay.checked = true;
    allDay.dispatchEvent(new Event("change", { bubbles: true }));
    form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
    expect(prevented).toBe(false);
    expect(startTime.disabled).toBe(true);
  });
});
