type LocalDateTimeFields = { date: string; time: string };

const detectBrowserTimeZone = (): string => {
  try {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || "";
  } catch {
    return "";
  }
};

export const formatUtcShowDateTime = (utc: string, timeZone: string): LocalDateTimeFields | null => {
  const instant = new Date(`${utc.replace(" ", "T")}Z`);
  if (!Number.isFinite(instant.getTime())) return null;

  try {
    const parts = new Intl.DateTimeFormat("en-CA", {
      timeZone,
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
      hour: "2-digit",
      minute: "2-digit",
      hourCycle: "h23",
    }).formatToParts(instant);
    const values = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
    if (!values.year || !values.month || !values.day || !values.hour || !values.minute) return null;
    return {
      date: `${values.year}-${values.month}-${values.day}`,
      time: `${values.hour}:${values.minute}`,
    };
  } catch {
    return null;
  }
};

const initForm = (form: HTMLFormElement, resolveTimeZone: () => string): void => {
  if (form.dataset.showDatetimeInitialized === "true") return;
  form.dataset.showDatetimeInitialized = "true";

  const allDay = form.querySelector<HTMLInputElement>("[data-show-all-day]");
  const timeZoneInput = form.querySelector<HTMLInputElement>("[data-browser-timezone]");
  const timeZoneLabel = form.querySelector<HTMLElement>("[data-show-timezone-label]");
  const error = form.querySelector<HTMLElement>("[data-show-datetime-error]");
  const startDate = form.querySelector<HTMLInputElement>("[data-show-start-date]");
  const startTime = form.querySelector<HTMLInputElement>("[data-show-start-time]");
  const endDate = form.querySelector<HTMLInputElement>("[data-show-end-date]");
  const endTime = form.querySelector<HTMLInputElement>("[data-show-end-time]");
  const startFields = form.querySelector<HTMLElement>("[data-show-start-fields]");
  const endFields = form.querySelector<HTMLElement>("[data-show-end-fields]");
  const timeZoneRow = form.querySelector<HTMLElement>("[data-show-timezone-row]");
  if (!allDay || !timeZoneInput || !startDate || !startTime || !endDate || !endTime) return;

  const timeZone = resolveTimeZone();
  let validTimeZone = timeZone;
  try {
    if (!validTimeZone) throw new RangeError("missing time zone");
    new Intl.DateTimeFormat("en", { timeZone: validTimeZone });
  } catch {
    validTimeZone = "";
  }
  timeZoneInput.value = validTimeZone;
  if (timeZoneLabel) {
    timeZoneLabel.textContent = validTimeZone
      ? `Detected time zone: ${validTimeZone}`
      : "Browser time zone unavailable; timed shows cannot be saved.";
  }

  const startUtc = form.dataset.showStartUtc || "";
  const endUtc = form.dataset.showEndUtc || "";
  const hasFlashedValues = form.dataset.showDatetimeFlashed === "true";
  if (!hasFlashedValues && (startUtc || endUtc)) {
    if (!startUtc || !endUtc || !validTimeZone) {
      allDay.checked = false;
      if (error) error.textContent = "Unable to display this timed show in the detected browser time zone.";
    } else {
      const localStart = formatUtcShowDateTime(startUtc, validTimeZone);
      const localEnd = formatUtcShowDateTime(endUtc, validTimeZone);
      if (!localStart || !localEnd) {
        allDay.checked = false;
        if (error) error.textContent = "Unable to display this timed show in the detected browser time zone.";
      } else {
        allDay.checked = false;
        startDate.value = localStart.date;
        startTime.value = localStart.time;
        endDate.value = localEnd.date;
        endTime.value = localEnd.time;
      }
    }
  }

  const updateMode = (): void => {
    const timed = !allDay.checked;
    startFields?.classList.toggle("is-hidden", !timed);
    endFields?.classList.toggle("is-hidden", !timed);
    timeZoneRow?.classList.toggle("is-hidden", !timed);
    startTime.disabled = !timed;
    endDate.disabled = !timed;
    endTime.disabled = !timed;
    startTime.required = timed;
    endDate.required = timed;
    endTime.required = timed;
  };
  allDay.addEventListener("change", updateMode);
  updateMode();

  let previousStartDate = startDate.value;
  startDate.addEventListener("change", () => {
    if (!endDate.value || endDate.value === previousStartDate) endDate.value = startDate.value;
    previousStartDate = startDate.value;
  });

  form.addEventListener("submit", (event) => {
    if (allDay.checked) return;
    let currentTimeZone = resolveTimeZone();
    try {
      if (!currentTimeZone) throw new RangeError("missing time zone");
      new Intl.DateTimeFormat("en", { timeZone: currentTimeZone });
    } catch {
      currentTimeZone = "";
    }
    if (!currentTimeZone) {
      event.preventDefault();
      if (error) error.textContent = "A detected browser time zone is required to save a timed show.";
      return;
    }
    timeZoneInput.value = currentTimeZone;
    if (error) error.textContent = "";
  });
};

export const formatUtcShowDateTimeRange = (startUtc: string, endUtc: string, timeZone: string): string | null => {
  const start = formatUtcShowDateTime(startUtc, timeZone);
  const end = formatUtcShowDateTime(endUtc, timeZone);
  if (!start || !end) return null;
  const dates = start.date === end.date ? start.date : `${start.date} – ${end.date}`;
  return `${dates} ${start.time}–${end.time}`;
};

export const initShowDateTimeForms = (
  scope: ParentNode = document,
  resolveTimeZone: () => string = detectBrowserTimeZone,
): void => {
  const forms: HTMLFormElement[] = [];
  if (scope instanceof HTMLFormElement && scope.matches("[data-show-datetime-form]")) forms.push(scope);
  scope.querySelectorAll<HTMLFormElement>("[data-show-datetime-form]").forEach((form) => forms.push(form));
  forms.forEach((form) => initForm(form, resolveTimeZone));

  const displays: HTMLElement[] = [];
  if (scope instanceof HTMLElement && scope.matches("[data-show-datetime-display]")) displays.push(scope);
  scope.querySelectorAll<HTMLElement>("[data-show-datetime-display]").forEach((element) => displays.push(element));
  const timeZone = resolveTimeZone();
  displays.forEach((element) => {
    const formatted = formatUtcShowDateTimeRange(
      element.dataset.showStartUtc ?? "",
      element.dataset.showEndUtc ?? "",
      timeZone,
    );
    if (formatted) element.textContent = formatted;
  });

  const timezoneLinks: HTMLAnchorElement[] = [];
  if (scope instanceof HTMLAnchorElement && scope.matches("[data-show-timezone-link]")) timezoneLinks.push(scope);
  scope.querySelectorAll<HTMLAnchorElement>("[data-show-timezone-link]").forEach((link) => timezoneLinks.push(link));
  if (timeZone) timezoneLinks.forEach((link) => {
    const url = new URL(link.href, window.location.origin);
    url.searchParams.set("timezone", timeZone);
    link.href = url.toString();
  });
};

initShowDateTimeForms();
document.addEventListener("htmx:afterSwap", (event) => {
  const target = (event as CustomEvent<{ target?: Node }>).detail?.target;
  initShowDateTimeForms(target instanceof Node ? target as ParentNode : document);
});
