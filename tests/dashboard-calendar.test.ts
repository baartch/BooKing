import { beforeEach, describe, expect, test } from "bun:test";
import { GlobalRegistrator } from "@happy-dom/global-registrator";

if (!GlobalRegistrator.isRegistered) GlobalRegistrator.register();

type Source = {
  id: string;
  url: string;
  color: string;
  extraParams: { team_id: number; timezone: string };
  failure?: () => void;
  success?: () => void;
};

type CalendarOptions = {
  initialView: string;
  timeZone: string;
  headerToolbar: { right: string };
  eventSources: Source[];
  loading: (loading: boolean) => void;
  eventsSet: (events: unknown[]) => void;
  eventContent: (info: { event: { title: string; extendedProps?: Record<string, string | undefined> }; timeText?: string }) => { domNodes: Node[] };
  eventClick: (info: {
    event: { title: string; extendedProps?: Record<string, string | undefined> };
    el: HTMLElement;
    jsEvent: { preventDefault: () => void };
  }) => void;
  [key: string]: unknown;
};

class FakeCalendar {
  static instances: FakeCalendar[] = [];
  readonly options: CalendarOptions;
  readonly sources = new Map<string, Source>();

  constructor(_el: HTMLElement, options: CalendarOptions) {
    this.options = options;
    options.eventSources.forEach((source) => this.sources.set(source.id, source));
    FakeCalendar.instances.push(this);
  }

  render(): void {}

  addEventSource(source: Source): void {
    this.sources.set(source.id, source);
  }

  getEventSourceById(id: string): { remove: () => void } | null {
    if (!this.sources.has(id)) return null;
    return { remove: () => this.sources.delete(id) };
  }
}

const buildCalendar = (teamMarkup: string): HTMLElement => {
  document.body.innerHTML = `<div data-dashboard-calendar data-calendar-events-url="/calendar-events.php">
    ${teamMarkup}<div data-calendar></div>
    <div data-calendar-error></div><div data-calendar-loading></div><div data-calendar-empty></div>
  </div>
  <dialog data-calendar-dialog>
    <h2 data-calendar-dialog-title></h2>
    <p data-calendar-dialog-team></p>
    <p data-calendar-dialog-description-label></p>
    <p data-calendar-dialog-description></p>
    <a data-calendar-dialog-link></a>
    <button data-calendar-dialog-close>Close</button>
  </dialog>`;
  return document.querySelector<HTMLElement>("[data-dashboard-calendar]")!;
};

describe("dashboard calendar initialization", () => {
  beforeEach(() => {
    document.body.innerHTML = "";
    document.documentElement.removeAttribute("data-theme");
    document.documentElement.removeAttribute("data-color-scheme");
    FakeCalendar.instances = [];
    (window as unknown as { FullCalendar: { Calendar: typeof FakeCalendar } }).FullCalendar = { Calendar: FakeCalendar };
  });

  test("defaults to an upcoming list with month and week choices", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar('<span hidden data-calendar-team data-team-id="7" data-team-name="Brass"></span>');

    initDashboardCalendar(root);

    expect(FakeCalendar.instances).toHaveLength(1);
    expect(FakeCalendar.instances).toHaveLength(1);
    const options = FakeCalendar.instances[0].options;
    expect(options.initialView).toBe("listFuture");
    expect(options.headerToolbar.right).toContain("dayGridMonth");
    expect(options.headerToolbar.right).toContain("timeGridWeek");
    expect(options.headerToolbar.right).toContain("listFuture");
    expect(options.headerToolbar.right).not.toContain("listYear");
    expect(options.headerToolbar.right).not.toContain("timeGridDay");
    const futureList = (options.views as { listFuture: { buttonText: string; visibleRange: (date: Date) => { start: Date; end: Date }; eventOrder: string } }).listFuture;
    expect(futureList.buttonText).toBe("List");
    expect(futureList.eventOrder).toBe("start");
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const pastDate = new Date(today);
    pastDate.setDate(pastDate.getDate() - 1);
    const range = futureList.visibleRange(pastDate);
    const expectedEnd = new Date(today);
    expectedEnd.setFullYear(expectedEnd.getFullYear() + 1);
    expect(range.start.getTime()).toBe(today.getTime());
    expect(range.end.getTime()).toBe(expectedEnd.getTime());
    expect(root.querySelector("[data-calendar-team-toggle]")).toBeNull();
  });

  test("creates a separate source for each team with its authorized team id", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar(`
      <label><input type="checkbox" checked data-calendar-team-toggle data-team-id="7" data-team-name="Brass"></label>
      <label><input type="checkbox" checked data-calendar-team-toggle data-team-id="8" data-team-name="Strings"></label>
    `);

    initDashboardCalendar(root);

    expect([...FakeCalendar.instances[0].sources.values()].map(({ id, url, extraParams }) => ({ id, url, extraParams }))).toEqual([
      { id: "team-7", url: "/calendar-events.php", extraParams: { team_id: 7, timezone: Intl.DateTimeFormat().resolvedOptions().timeZone } },
      { id: "team-8", url: "/calendar-events.php", extraParams: { team_id: 8, timezone: Intl.DateTimeFormat().resolvedOptions().timeZone } },
    ]);
    expect(FakeCalendar.instances[0].options.timeZone).toBe("local");
    expect(new Set([...FakeCalendar.instances[0].sources.values()].map(({ color }) => color)).size).toBe(2);
  });

  test("removes and restores a team's source without duplicates", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar('<label><input type="checkbox" checked data-calendar-team-toggle data-team-id="7" data-team-name="Brass"></label>');

    initDashboardCalendar(root);
    const calendar = FakeCalendar.instances[0];
    const toggle = root.querySelector<HTMLInputElement>("[data-calendar-team-toggle]")!;

    toggle.checked = false;
    toggle.dispatchEvent(new Event("change", { bubbles: true }));
    expect(calendar.sources.has("team-7")).toBe(false);

    toggle.checked = true;
    toggle.dispatchEvent(new Event("change", { bubbles: true }));
    toggle.dispatchEvent(new Event("change", { bubbles: true }));
    expect(calendar.sources.size).toBe(1);
  });

  test("does not initialize the same calendar element twice", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar('<span hidden data-calendar-team data-team-id="7" data-team-name="Brass"></span>');

    initDashboardCalendar(root);
    initDashboardCalendar(root);

    expect(FakeCalendar.instances).toHaveLength(1);
  });

  test("shows an empty state after enabled sources finish with no events", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar('<span hidden data-calendar-team data-team-id="7" data-team-name="Brass"></span>');
    initDashboardCalendar(root);
    const calendar = FakeCalendar.instances[0];

    calendar.options.loading(true);
    calendar.options.eventsSet([]);
    expect(root.querySelector<HTMLElement>("[data-calendar-empty]")!.classList.contains("is-hidden")).toBe(true);
    calendar.options.loading(false);
    expect(root.querySelector<HTMLElement>("[data-calendar-empty]")!.textContent).toContain("No shows or tasks");
  });

  test("reports a failed team source without hiding the failure", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar('<span hidden data-calendar-team data-team-id="7" data-team-name="Brass"></span>');
    initDashboardCalendar(root);
    FakeCalendar.instances[0].sources.get("team-7")!.failure?.();

    const error = root.querySelector<HTMLElement>("[data-calendar-error]")!;
    expect(error.textContent).toContain("Brass");
    expect(error.classList.contains("is-hidden")).toBe(false);
  });

  test("explains when every team is switched off", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar('<label><input type="checkbox" checked data-calendar-team-toggle data-team-id="7" data-team-name="Brass"></label>');
    initDashboardCalendar(root);
    const toggle = root.querySelector<HTMLInputElement>("[data-calendar-team-toggle]")!;
    toggle.checked = false;
    toggle.dispatchEvent(new Event("change", { bubbles: true }));

    expect(root.querySelector<HTMLElement>("[data-calendar-empty]")!.textContent).toContain("Select at least one team");
  });

  test("shows a useful error when the FullCalendar script is unavailable", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    delete (window as unknown as { FullCalendar?: unknown }).FullCalendar;
    const root = buildCalendar('<span hidden data-calendar-team data-team-id="7" data-team-name="Brass"></span>');
    initDashboardCalendar(root);

    expect(root.querySelector<HTMLElement>("[data-calendar-error]")!.textContent).toContain("Calendar failed to load");
    expect(FakeCalendar.instances).toHaveLength(0);
  });

  test("renders an explicit state and does not initialize when there are no teams", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar("");
    initDashboardCalendar(root);

    expect(root.querySelector<HTMLElement>("[data-calendar-empty]")!.textContent).toContain("No teams are available");
    expect(FakeCalendar.instances).toHaveLength(0);
  });

  test("keeps a partial feed failure visible when another team succeeds", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar(`
      <label><input type="checkbox" checked data-calendar-team-toggle data-team-id="7" data-team-name="Brass"></label>
      <label><input type="checkbox" checked data-calendar-team-toggle data-team-id="8" data-team-name="Strings"></label>
    `);
    initDashboardCalendar(root);
    const sources = FakeCalendar.instances[0].sources;
    sources.get("team-7")!.failure?.();
    sources.get("team-8")!.success?.();

    const error = root.querySelector<HTMLElement>("[data-calendar-error]")!;
    expect(error.textContent).toContain("Brass");
    expect(error.classList.contains("is-hidden")).toBe(false);
  });

  test("previews show names and notes as text with its team and detail link", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar('<span hidden data-calendar-team data-team-id="7" data-team-name="Brass"></span>');
    initDashboardCalendar(root);
    const dialog = document.querySelector<HTMLDialogElement>("[data-calendar-dialog]")!;
    const dialogControl = dialog as unknown as { showModal: () => void; close: () => void };
    dialogControl.showModal = () => { dialog.open = true; };
    dialogControl.close = () => {
      dialog.open = false;
      dialog.dispatchEvent(new Event("close"));
    };
    let previewFocused = false;
    dialog.querySelector<HTMLAnchorElement>("[data-calendar-dialog-link]")!.focus = () => { previewFocused = true; };
    const eventEl = document.createElement("button");
    document.body.append(eventEl);
    let prevented = false;

    FakeCalendar.instances[0].options.eventClick({
      event: {
        title: "Concert <script>",
        extendedProps: {
          kind: "show",
          teamName: "Brass",
          description: "<img src=x onerror=alert(1)>",
          detailUrl: "/app/controllers/team/index.php?tab=shows&team_id=7&show_id=11",
        },
      },
      el: eventEl,
      jsEvent: { preventDefault: () => { prevented = true; } },
    });

    expect(prevented).toBe(true);
    expect(dialog.open).toBe(true);
    expect(previewFocused).toBe(true);
    expect(dialog.querySelector("[data-calendar-dialog-title]")!.textContent).toBe("Concert <script>");
    expect(dialog.querySelector("[data-calendar-dialog-team]")!.textContent).toBe("Brass");
    expect(dialog.querySelector("[data-calendar-dialog-description-label]")!.textContent).toBe("Notes");
    expect(dialog.querySelector("[data-calendar-dialog-description]")!.textContent).toBe("<img src=x onerror=alert(1)>");
    expect(dialog.querySelector("img")).toBeNull();
    expect((dialog.querySelector<HTMLAnchorElement>("[data-calendar-dialog-link]")!).getAttribute("href")).toBe("/app/controllers/team/index.php?tab=shows&team_id=7&show_id=11");
    expect(dialog.querySelector("[data-calendar-dialog-link]")!.textContent).toContain("show");
  });

  test("previews task title and description, and restores event focus on close", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar('<span hidden data-calendar-team data-team-id="7" data-team-name="Brass"></span>');
    initDashboardCalendar(root);
    const dialog = document.querySelector<HTMLDialogElement>("[data-calendar-dialog]")!;
    const dialogControl = dialog as unknown as { showModal: () => void; close: () => void };
    dialogControl.showModal = () => { dialog.open = true; };
    dialogControl.close = () => {
      dialog.open = false;
      dialog.dispatchEvent(new Event("close"));
    };
    const eventEl = document.createElement("button");
    document.body.append(eventEl);

    FakeCalendar.instances[0].options.eventClick({
      event: {
        title: "Book the hall",
        extendedProps: {
          kind: "task",
          teamName: "Brass",
          description: "Call before Friday",
          detailUrl: "/app/controllers/team/index.php?tab=tasks&team_id=7&task_id=21",
        },
      },
      el: eventEl,
      jsEvent: { preventDefault: () => {} },
    });

    expect(dialog.querySelector("[data-calendar-dialog-title]")!.textContent).toBe("Book the hall");
    expect(dialog.querySelector("[data-calendar-dialog-description-label]")!.textContent).toBe("Description");
    expect(dialog.querySelector("[data-calendar-dialog-description]")!.textContent).toBe("Call before Friday");
    expect((dialog.querySelector<HTMLAnchorElement>("[data-calendar-dialog-link]")!).getAttribute("href")).toBe("/app/controllers/team/index.php?tab=tasks&team_id=7&task_id=21");

    eventEl.focus();
    dialog.querySelector<HTMLButtonElement>("[data-calendar-dialog-close]")!.click();
    expect(dialog.open).toBe(false);
    expect(document.activeElement).toBe(eventEl);
  });

  test("identifies event type in text as well as by team color", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar('<span hidden data-calendar-team data-team-id="7" data-team-name="Brass"></span>');
    initDashboardCalendar(root);
    const calendar = FakeCalendar.instances[0];
    const showContent = calendar.options.eventContent({ event: { title: "Concert", extendedProps: { kind: "show", teamName: "Brass" } } });
    const taskContent = calendar.options.eventContent({ event: { title: "Book venue", extendedProps: { kind: "task", teamName: "Brass" } } });
    const timedShowContent = calendar.options.eventContent({ event: { title: "Concert", extendedProps: { kind: "show", teamName: "Brass" } }, timeText: "19:30" });

    expect(showContent.domNodes.map((node) => node.textContent).join("")).toContain("Brass");
    expect(showContent.domNodes.map((node) => node.textContent).join("")).toContain("Show");
    expect(taskContent.domNodes.map((node) => node.textContent).join("")).toContain("Brass");
    expect(taskContent.domNodes.map((node) => node.textContent).join("")).toContain("Task");
    expect(timedShowContent.domNodes.map((node) => node.textContent).join("")).toContain("19:30");
  });

  test("replaces old preview content when a later entry has no notes", async () => {
    const { initDashboardCalendar } = await import("../src/dashboard-calendar.js");
    const root = buildCalendar('<span hidden data-calendar-team data-team-id="7" data-team-name="Brass"></span>');
    initDashboardCalendar(root);
    const dialog = document.querySelector<HTMLDialogElement>("[data-calendar-dialog]")!;
    const dialogControl = dialog as unknown as { showModal: () => void; close: () => void };
    dialogControl.showModal = () => { dialog.open = true; };
    dialogControl.close = () => { dialog.open = false; dialog.dispatchEvent(new Event("close")); };
    const eventEl = document.createElement("button");
    document.body.append(eventEl);
    const click = FakeCalendar.instances[0].options.eventClick;
    const clickInfo = (title: string, kind: string, description: string) => click({
      event: { title, extendedProps: { kind, teamName: "Brass", description } },
      el: eventEl,
      jsEvent: { preventDefault: () => {} },
    });

    clickInfo("Concert", "show", "Old notes");
    clickInfo("New task", "task", "");

    expect(dialog.querySelector("[data-calendar-dialog-title]")!.textContent).toBe("New task");
    expect(dialog.querySelector("[data-calendar-dialog-description]")!.textContent).toBe("");
    expect((dialog.querySelector<HTMLElement>("[data-calendar-dialog-description]")!).hidden).toBe(true);
    expect((dialog.querySelector<HTMLElement>("[data-calendar-dialog-description-label]")!).hidden).toBe(true);
  });

  test("maps the app's explicit and system theme choices to FullCalendar's palette", async () => {
    const { syncDashboardCalendarColorScheme } = await import("../src/dashboard-calendar.js");
    const root = document.documentElement;

    root.setAttribute("data-theme", "dark");
    syncDashboardCalendarColorScheme(root, false);
    expect(root.getAttribute("data-color-scheme")).toBe("dark");

    root.setAttribute("data-theme", "light");
    syncDashboardCalendarColorScheme(root, true);
    expect(root.hasAttribute("data-color-scheme")).toBe(false);

    root.removeAttribute("data-theme");
    syncDashboardCalendarColorScheme(root, true);
    expect(root.getAttribute("data-color-scheme")).toBe("dark");
    syncDashboardCalendarColorScheme(root, false);
    expect(root.hasAttribute("data-color-scheme")).toBe(false);
  });
});
