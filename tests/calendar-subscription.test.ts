import { beforeEach, describe, expect, test } from "bun:test";
import { GlobalRegistrator } from "@happy-dom/global-registrator";

if (!GlobalRegistrator.isRegistered) GlobalRegistrator.register();

type Fetcher = (input: RequestInfo | URL, init?: RequestInit) => Promise<Response>;

const buildControls = (teamMarkup: string, multiple = false): HTMLElement => {
  const teamInput = multiple
    ? `<select name="team_id" data-subscription-team-select><option value="">Choose a team</option><option value="7">Brass</option><option value="8">Strings</option></select>`
    : `<input type="hidden" name="team_id" value="7" data-subscription-team-id>`;
  document.body.innerHTML = `<section data-calendar-subscription data-action-url="/calendar-subscription.php">
    ${teamMarkup}
    <form data-subscription-form>
      <input type="hidden" name="csrf_token" value="csrf-fixture" data-subscription-csrf>
      ${teamInput}
      <button type="submit" data-subscription-generate>Generate subscription URL</button>
    </form>
    <p data-subscription-active-status class="is-hidden"></p>
    <p data-subscription-message role="status" aria-live="polite"></p>
    <button type="button" data-subscription-revoke class="is-hidden">Revoke</button>
    <p data-subscription-error class="is-hidden" role="alert"></p>
    <div data-subscription-result class="is-hidden">
      <input type="url" readonly data-subscription-url>
      <button type="button" data-subscription-copy>Copy URL</button>
      <span data-subscription-copy-status role="status"></span>
    </div>
  </section>`;
  return document.querySelector<HTMLElement>("[data-calendar-subscription]")!;
};

describe("dashboard calendar subscriptions", () => {
  beforeEach(() => { document.body.innerHTML = ""; });

  test("requires a team selection when multiple teams are available", async () => {
    const { initCalendarSubscriptionControls } = await import("../src/calendar-subscription.js");
    const root = buildControls('<span hidden data-subscription-team-status data-team-id="7" data-active="false"></span><span hidden data-subscription-team-status data-team-id="8" data-active="true"></span>', true);
    initCalendarSubscriptionControls(root);
    expect((root.querySelector("[data-subscription-team-select]") as HTMLSelectElement).value).toBe("");
    expect(root.querySelector<HTMLButtonElement>("[data-subscription-revoke]")!.hidden).toBe(true);
  });

  test("generates, displays, and copies a one-time subscription URL", async () => {
    const { submitCalendarSubscriptionAction, copyCalendarSubscriptionUrl } = await import("../src/calendar-subscription.js");
    const root = buildControls('<span hidden data-subscription-team-status data-team-id="7" data-active="false"></span>');
    const input = root.querySelector<HTMLInputElement>("[data-subscription-team-id]")!;
    const fetchCalls: Array<{ url: string; body: string }> = [];
    const fetcher: Fetcher = async (url, init) => {
      fetchCalls.push({ url: String(url), body: String(init?.body ?? "") });
      return new Response(JSON.stringify({ active: true, url: "https://booking.example/feed.php?token=secret-once" }), { status: 200 });
    };
    await submitCalendarSubscriptionAction(root, "generate", { fetcher, confirmAction: () => true });
    expect(fetchCalls[0].url).toBe("/calendar-subscription.php");
    expect(new URLSearchParams(fetchCalls[0].body).get("csrf_token")).toBe("csrf-fixture");
    expect(new URLSearchParams(fetchCalls[0].body).get("team_id")).toBe("7");
    expect(new URLSearchParams(fetchCalls[0].body).get("action")).toBe("generate");
    expect(input.value).toBe("7");
    expect(root.querySelector<HTMLInputElement>("[data-subscription-url]")!.value).toBe("https://booking.example/feed.php?token=secret-once");
    expect(root.querySelector("[data-subscription-result]")?.classList.contains("is-hidden")).toBe(false);
    let copied = "";
    await copyCalendarSubscriptionUrl(root, async (value) => { copied = value; });
    expect(copied).toBe("https://booking.example/feed.php?token=secret-once");
  });

  test("detects a stale page with an active URL before replacing it", async () => {
    const { submitCalendarSubscriptionAction } = await import("../src/calendar-subscription.js");
    const root = buildControls('<span hidden data-subscription-team-status data-team-id="7" data-active="false"></span>');
    const calls: string[] = [];
    const fetcher: Fetcher = async (_url, init) => {
      const body = new URLSearchParams(String(init?.body ?? ""));
      calls.push(body.get("confirm_replace") ?? "missing");
      if (calls.length === 1) return new Response(JSON.stringify({ error: "An active URL exists; confirm regeneration." }), { status: 409 });
      return new Response(JSON.stringify({ active: true, url: "https://booking.example/feed.php?token=new-token" }), { status: 200 });
    };
    await submitCalendarSubscriptionAction(root, "generate", { fetcher, confirmAction: () => true });
    expect(root.querySelector<HTMLElement>("[data-subscription-team-status]")?.dataset.active).toBe("true");
    expect(root.querySelector<HTMLButtonElement>("[data-subscription-generate]")?.textContent).toContain("Regenerate");
    await submitCalendarSubscriptionAction(root, "generate", { fetcher, confirmAction: () => true });
    expect(calls).toEqual(["0", "1"]);
  });

  test("confirms regeneration and revocation before invalidating an active URL", async () => {
    const { submitCalendarSubscriptionAction } = await import("../src/calendar-subscription.js");
    const root = buildControls('<span hidden data-subscription-team-status data-team-id="7" data-active="true"></span>');
    const teamInput = root.querySelector<HTMLInputElement>("[data-subscription-team-id]")!;
    teamInput.value = "7";
    let calls = 0;
    const fetcher: Fetcher = async () => { calls++; return new Response(JSON.stringify({ active: false }), { status: 200 }); };
    await submitCalendarSubscriptionAction(root, "generate", { fetcher, confirmAction: () => false });
    await submitCalendarSubscriptionAction(root, "revoke", { fetcher, confirmAction: () => false });
    expect(calls).toBe(0);

    const revokeFetcher: Fetcher = async (_url, init) => {
      calls++;
      expect(new URLSearchParams(String(init?.body ?? '')).get('action')).toBe('revoke');
      return new Response(JSON.stringify({ active: false }), { status: 200 });
    };
    await submitCalendarSubscriptionAction(root, "revoke", { fetcher: revokeFetcher, confirmAction: () => true });
    expect(calls).toBe(1);
    expect(root.querySelector('[data-subscription-message]')?.textContent).toContain('revoked');
  });
});
