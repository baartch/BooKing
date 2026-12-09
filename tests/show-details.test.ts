import { expect, test } from "bun:test";
import { GlobalRegistrator } from "@happy-dom/global-registrator";
import { execFileSync } from "node:child_process";

if (!GlobalRegistrator.isRegistered) GlobalRegistrator.register();

const renderShowList = (state: string): string => {
  const php = `
    define('BASE_PATH', '/booking');
    function renderCsrfField(): void {}
    $fixture = json_decode(stream_get_contents(STDIN), true);
    $shows = [[
      'id' => 21, 'show_date' => '2026-07-18', 'state' => $fixture['state'],
      'venue_text' => '', 'artist_fee' => null,
    ]];
    $baseUrl = '/shows';
    $baseQuery = [];
    $activeTeamId = 7;
    $searchQuery = '';
    require 'app/views/team/shows/list.php';
  `;
  return execFileSync("php", ["-r", php], {
    encoding: "utf8",
    input: JSON.stringify({ state }),
  });
};

const renderShowDetails = (state: string | null): string => {
  const php = `
    define('BASE_PATH', '/booking');
    function getCsrfToken(): string { return 'token'; }
    $fixture = json_decode(stream_get_contents(STDIN), true);
    $activeShow = ['id' => 21, 'name' => 'Summer Show', 'show_date' => '2026-07-18', 'state' => $fixture['state']];
    $activeShowSongs = [];
    $showLinks = [];
    $baseUrl = '/shows';
    $baseQuery = [];
    $activeTeamId = 7;
    $searchQuery = '';
    require 'app/views/team/shows/detail.php';
  `;
  return execFileSync("php", ["-r", php], {
    encoding: "utf8",
    input: JSON.stringify({ state }),
  });
};

test("show details display each show state with the matching list icon and color", () => {
  const cases = [
    { state: "provisional", label: "Provisional", icon: "fa-circle-question", color: "has-text-warning" },
    { state: "definitely", label: "Definitely", icon: "fa-circle-check", color: "has-text-success" },
    { state: "canceled", label: "Canceled", icon: "fa-circle-xmark", color: "has-text-danger" },
  ];

  for (const item of cases) {
    document.body.innerHTML = renderShowDetails(item.state);
    const row = Array.from(document.querySelectorAll("tr")).find((candidate) => candidate.querySelector("th")?.textContent === "State");
    expect(row).toBeDefined();
    expect(row?.querySelector("td")?.textContent?.trim()).toBe(item.label);
    expect(row?.querySelector(`.${item.color} .${item.icon}`)).not.toBeNull();
  }

  document.body.innerHTML = "";
});

test("show details default an unknown state to provisional", () => {
  document.body.innerHTML = renderShowDetails("unexpected");
  const row = Array.from(document.querySelectorAll("tr")).find((candidate) => candidate.querySelector("th")?.textContent === "State");
  expect(row?.querySelector("td")?.textContent?.trim()).toBe("Provisional");
  expect(row?.querySelector(".has-text-warning .fa-circle-question")).not.toBeNull();
  document.body.innerHTML = "";
});

test("show list renders each state with its shared label, icon, and color", () => {
  const cases = [
    { state: "provisional", label: "Provisional", icon: "fa-circle-question", color: "has-text-warning" },
    { state: "definitely", label: "Definitely", icon: "fa-circle-check", color: "has-text-success" },
    { state: "canceled", label: "Canceled", icon: "fa-circle-xmark", color: "has-text-danger" },
  ];

  for (const item of cases) {
    document.body.innerHTML = renderShowList(item.state);
    const stateCell = document.querySelector("tbody tr td:nth-child(2)");
    expect(stateCell?.textContent?.trim()).toBe(item.label);
    expect(stateCell?.querySelector(`.${item.color} .${item.icon}`)).not.toBeNull();
  }

  document.body.innerHTML = "";
});

test("show state definitions centrally provide the existing values, labels, icons, and colors", () => {
  const php = `
    require 'app/models/team/show_state.php';
    echo json_encode(getShowStateOptions());
  `;
  const output = execFileSync("php", ["-r", php], { encoding: "utf8" });
  expect(JSON.parse(output)).toEqual({
    provisional: { label: "Provisional", icon: "fa-circle-question", color: "has-text-warning" },
    definitely: { label: "Definitely", icon: "fa-circle-check", color: "has-text-success" },
    canceled: { label: "Canceled", icon: "fa-circle-xmark", color: "has-text-danger" },
  });
});

test("shared show state renderer returns the matching label, icon, and color", () => {
  const cases = [
    { state: "provisional", label: "Provisional", icon: "fa-circle-question", color: "has-text-warning" },
    { state: "definitely", label: "Definitely", icon: "fa-circle-check", color: "has-text-success" },
    { state: "canceled", label: "Canceled", icon: "fa-circle-xmark", color: "has-text-danger" },
    { state: "unexpected", label: "Provisional", icon: "fa-circle-question", color: "has-text-warning" },
  ];

  for (const item of cases) {
    const php = `
      $fixture = json_decode(stream_get_contents(STDIN), true);
      require 'app/models/team/show_state.php';
      echo renderShowState(['state' => $fixture['state']]);
    `;
    const html = execFileSync("php", ["-r", php], {
      encoding: "utf8",
      input: JSON.stringify({ state: item.state }),
    });
    document.body.innerHTML = html;
    expect(document.body.textContent?.trim()).toBe(item.label);
    expect(document.body.querySelector(`.${item.color} .${item.icon}`)).not.toBeNull();
  }

  document.body.innerHTML = "";
});
