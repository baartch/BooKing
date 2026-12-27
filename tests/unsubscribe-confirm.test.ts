import { beforeEach, describe, expect, test } from "bun:test";
import { GlobalRegistrator } from "@happy-dom/global-registrator";
if (!GlobalRegistrator.isRegistered) GlobalRegistrator.register();

describe("unsubscribe confirmation", () => {
  let confirmMessages: string[];
  let confirmUnsubscribeRequest: (element: HTMLElement) => boolean;
  let initUnsubscribeConfirm: () => void;

  beforeEach(async () => {
    ({ confirmUnsubscribeRequest, initUnsubscribeConfirm } = await import(
      "../src/email.js"
    ));
    document.body.innerHTML = "";
    confirmMessages = [];
    window.confirm = (message?: string): boolean => {
      confirmMessages.push(message ?? "");
      return true;
    };
  });

  test("asks to confirm the target domain and returns the user's choice", () => {
    const form = document.createElement("form");
    form.dataset.unsubscribeDomain = "ml.example.com";
    window.confirm = (message?: string): boolean => {
      confirmMessages.push(message ?? "");
      return false;
    };

    expect(confirmUnsubscribeRequest(form)).toBe(false);
    expect(confirmMessages).toHaveLength(1);
    expect(confirmMessages[0]).toContain("ml.example.com");
  });

  test("prevents a declined one-click form submission", () => {
    const form = document.createElement("form");
    form.dataset.unsubscribeForm = "";
    form.dataset.unsubscribeDomain = "ml.example.com";
    document.body.append(form);
    window.confirm = (message?: string): boolean => {
      confirmMessages.push(message ?? "");
      return false;
    };

    initUnsubscribeConfirm();
    const event = new Event("submit", { bubbles: true, cancelable: true });
    form.dispatchEvent(event);

    expect(event.defaultPrevented).toBe(true);
    expect(confirmMessages).toHaveLength(1);
    expect(confirmMessages[0]).toContain("ml.example.com");
  });

  test("allows accepted form submission and binds only once", () => {
    const form = document.createElement("form");
    form.dataset.unsubscribeForm = "";
    form.dataset.unsubscribeDomain = "ml.example.com";
    document.body.append(form);

    initUnsubscribeConfirm();
    initUnsubscribeConfirm();
    const event = new Event("submit", { bubbles: true, cancelable: true });
    form.dispatchEvent(event);

    expect(event.defaultPrevented).toBe(false);
    expect(confirmMessages).toHaveLength(1);
  });

  test("prevents a declined HTTPS unsubscribe link click", () => {
    const link = document.createElement("a");
    link.href = "https://ml.example.com/u";
    link.dataset.unsubscribeLink = "";
    link.dataset.unsubscribeDomain = "ml.example.com";
    document.body.append(link);
    window.confirm = (message?: string): boolean => {
      confirmMessages.push(message ?? "");
      return false;
    };

    initUnsubscribeConfirm();
    const event = new MouseEvent("click", { bubbles: true, cancelable: true });
    link.dispatchEvent(event);

    expect(event.defaultPrevented).toBe(true);
    expect(confirmMessages).toHaveLength(1);
    expect(confirmMessages[0]).toContain("ml.example.com");
  });

  test("prevents a declined middle-click on an HTTPS unsubscribe link", () => {
    const link = document.createElement("a");
    link.href = "https://ml.example.com/u";
    link.dataset.unsubscribeLink = "";
    link.dataset.unsubscribeDomain = "ml.example.com";
    document.body.append(link);
    window.confirm = (message?: string): boolean => {
      confirmMessages.push(message ?? "");
      return false;
    };

    initUnsubscribeConfirm();
    const event = new MouseEvent("auxclick", {
      button: 1,
      bubbles: true,
      cancelable: true,
    });
    link.dispatchEvent(event);

    expect(event.defaultPrevented).toBe(true);
    expect(confirmMessages).toHaveLength(1);
    expect(confirmMessages[0]).toContain("ml.example.com");
  });
});
