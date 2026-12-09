export type CalendarSubscriptionAction = "generate" | "revoke";
export type CalendarSubscriptionFetch = (input: RequestInfo | URL, init?: RequestInit) => Promise<Response>;
export type CalendarSubscriptionOptions = {
  fetcher?: CalendarSubscriptionFetch;
  confirmAction?: (message: string) => boolean;
  writeClipboard?: (value: string) => Promise<void>;
};

type SubscriptionResponse = { active?: boolean; url?: string; error?: string };

const defaultFetcher: CalendarSubscriptionFetch = (input, init) => fetch(input, init);
const defaultConfirm = (message: string): boolean => window.confirm(message);
const defaultWriteClipboard = async (value: string): Promise<void> => {
  if (!navigator.clipboard?.writeText) throw new Error("Clipboard access is unavailable.");
  await navigator.clipboard.writeText(value);
};

const selectedTeamId = (root: HTMLElement): string => {
  const select = root.querySelector<HTMLSelectElement>("[data-subscription-team-select]");
  if (select) return select.value;
  return root.querySelector<HTMLInputElement>("[data-subscription-team-id]")?.value ?? "";
};

const teamMarker = (root: HTMLElement, teamId: string): HTMLElement | null =>
  Array.from(root.querySelectorAll<HTMLElement>("[data-subscription-team-status]"))
    .find((marker) => marker.dataset.teamId === teamId) ?? null;

const clearResult = (root: HTMLElement): void => {
  const result = root.querySelector<HTMLElement>("[data-subscription-result]");
  const urlInput = root.querySelector<HTMLInputElement>("[data-subscription-url]");
  if (urlInput) urlInput.value = "";
  result?.classList.add("is-hidden");
  if (result) result.hidden = true;
  const copyStatus = root.querySelector<HTMLElement>("[data-subscription-copy-status]");
  if (copyStatus) copyStatus.textContent = "";
};

const updateTeamStatus = (root: HTMLElement): void => {
  const teamId = selectedTeamId(root);
  const marker = teamId === "" ? null : teamMarker(root, teamId);
  const active = marker?.dataset.active === "true";
  const generate = root.querySelector<HTMLButtonElement>("[data-subscription-generate]");
  const revoke = root.querySelector<HTMLButtonElement>("[data-subscription-revoke]");
  const status = root.querySelector<HTMLElement>("[data-subscription-active-status]");
  if (generate) generate.textContent = active ? "Regenerate subscription URL" : "Generate subscription URL";
  if (revoke) {
    revoke.hidden = !active;
    revoke.classList.toggle("is-hidden", !active);
  }
  if (status) {
    status.hidden = !active;
    status.classList.toggle("is-hidden", !active);
  }
};

const setMessage = (root: HTMLElement, message: string): void => {
  const status = root.querySelector<HTMLElement>("[data-subscription-message]");
  if (status) status.textContent = message;
};

const setError = (root: HTMLElement, message: string): void => {
  const error = root.querySelector<HTMLElement>("[data-subscription-error]");
  if (!error) return;
  error.textContent = message;
  error.hidden = message === "";
  error.classList.toggle("is-hidden", message === "");
};

export const submitCalendarSubscriptionAction = async (
  root: HTMLElement,
  action: CalendarSubscriptionAction,
  options: CalendarSubscriptionOptions = {},
): Promise<void> => {
  const teamId = selectedTeamId(root);
  if (!/^\d+$/.test(teamId) || Number(teamId) <= 0) {
    setError(root, "Choose a team first.");
    return;
  }

  const marker = teamMarker(root, teamId);
  const active = marker?.dataset.active === "true";
  const confirmAction = options.confirmAction ?? defaultConfirm;
  let confirmedReplacement = false;
  if (action === "generate" && active) {
    if (!confirmAction("Regenerate this URL? The current Thunderbird subscription will stop working.")) return;
    confirmedReplacement = true;
  }
  if (action === "revoke" && !confirmAction("Revoke this URL? The Thunderbird subscription will stop working.")) return;

  const form = root.querySelector<HTMLFormElement>("[data-subscription-form]");
  const actionUrl = root.dataset.actionUrl;
  const csrfToken = form?.querySelector<HTMLInputElement>("[name=csrf_token]")?.value ?? "";
  if (!form || !actionUrl || csrfToken === "") {
    setError(root, "Calendar subscription controls are unavailable.");
    return;
  }

  const body = new URLSearchParams({ action, team_id: teamId, csrf_token: csrfToken, confirm_replace: confirmedReplacement ? "1" : "0" });
  setError(root, "");
  setMessage(root, "");
  try {
    const response = await (options.fetcher ?? defaultFetcher)(actionUrl, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Accept": "application/json", "Content-Type": "application/x-www-form-urlencoded;charset=UTF-8" },
      body: body.toString(),
    });
    const payload = await response.json() as SubscriptionResponse;
    if (response.status === 409 && action === "generate") {
      if (marker) marker.dataset.active = "true";
      updateTeamStatus(root);
      setMessage(root, payload.error || "An active subscription exists. Regeneration now requires confirmation.");
      return;
    }
    if (!response.ok) throw new Error(payload.error || "Unable to update calendar subscription.");

    const result = root.querySelector<HTMLElement>("[data-subscription-result]");
    if (action === "generate") {
      if (!payload.url) throw new Error("The server did not return a subscription URL.");
      const parsed = new URL(payload.url);
      if (parsed.protocol !== "https:") throw new Error("The subscription URL must use HTTPS.");
      const urlInput = root.querySelector<HTMLInputElement>("[data-subscription-url]");
      if (!urlInput || !result) throw new Error("Calendar subscription controls are unavailable.");
      urlInput.value = payload.url;
      setMessage(root, "Subscription URL generated. Copy it now; it cannot be shown again after leaving this page.");
      result.hidden = false;
      result.classList.remove("is-hidden");
      if (marker) marker.dataset.active = "true";
      const status = root.querySelector<HTMLElement>("[data-subscription-active-status]");
      if (status) {
        status.textContent = "This URL is active. Copy it into Thunderbird now; it cannot be shown again after leaving this page.";
        status.hidden = false;
        status.classList.remove("is-hidden");
      }
    } else {
      clearResult(root);
      if (marker) marker.dataset.active = "false";
      setMessage(root, "The subscription URL has been revoked.");
    }
    updateTeamStatus(root);
  } catch (error) {
    setError(root, error instanceof Error ? error.message : "Unable to update calendar subscription.");
  }
};

export const copyCalendarSubscriptionUrl = async (
  root: HTMLElement,
  writeClipboard: (value: string) => Promise<void> = defaultWriteClipboard,
): Promise<boolean> => {
  const url = root.querySelector<HTMLInputElement>("[data-subscription-url]")?.value ?? "";
  const status = root.querySelector<HTMLElement>("[data-subscription-copy-status]");
  if (!url) {
    if (status) status.textContent = "Generate a URL before copying.";
    return false;
  }
  try {
    await writeClipboard(url);
    if (status) status.textContent = "Calendar URL copied.";
    return true;
  } catch {
    const input = root.querySelector<HTMLInputElement>("[data-subscription-url]");
    input?.select();
    if (status) status.textContent = "Copy failed; select and copy the URL manually.";
    return false;
  }
};

export const initCalendarSubscriptionControls = (scope: ParentNode = document, options: CalendarSubscriptionOptions = {}): void => {
  const roots: HTMLElement[] = [];
  if (scope instanceof HTMLElement && scope.matches("[data-calendar-subscription]")) roots.push(scope);
  scope.querySelectorAll<HTMLElement>("[data-calendar-subscription]").forEach((root) => roots.push(root));

  roots.forEach((root) => {
    if (root.dataset.subscriptionInitialized === "true") return;
    root.dataset.subscriptionInitialized = "true";
    const form = root.querySelector<HTMLFormElement>("[data-subscription-form]");
    const select = root.querySelector<HTMLSelectElement>("[data-subscription-team-select]");
    const revoke = root.querySelector<HTMLButtonElement>("[data-subscription-revoke]");
    const copy = root.querySelector<HTMLButtonElement>("[data-subscription-copy]");
    form?.addEventListener("submit", (event) => {
      event.preventDefault();
      void submitCalendarSubscriptionAction(root, "generate", options);
    });
    revoke?.addEventListener("click", () => { void submitCalendarSubscriptionAction(root, "revoke", options); });
    copy?.addEventListener("click", () => { void copyCalendarSubscriptionUrl(root, options.writeClipboard); });
    select?.addEventListener("change", () => {
      clearResult(root);
      setError(root, "");
      setMessage(root, "");
      updateTeamStatus(root);
    });
    updateTeamStatus(root);
  });
};

const startSubscriptionControls = (): void => initCalendarSubscriptionControls(document);
if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", startSubscriptionControls, { once: true });
} else {
  startSubscriptionControls();
}
