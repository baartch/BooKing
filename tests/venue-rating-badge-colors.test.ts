import { expect, test } from 'bun:test';
import { readFileSync } from 'node:fs';

const chrome = Bun.which('google-chrome') ?? Bun.which('chromium') ?? Bun.which('chromium-browser');

(chrome ? test : test.skip)('venue rating badge colors override Bulma tag styling', () => {
  const css = readFileSync('app/public/css/global.css', 'utf8');
  const html = `<!doctype html><html><head><style>
    .tag:not(body) { background-color: rgb(0, 0, 0); color: rgb(0, 0, 0); }
    ${css}
  </style></head><body>
    <span class="tag venue-rating-a">A</span><span class="tag venue-rating-b">B</span><span class="tag venue-rating-c">C</span>
    <script>
      document.documentElement.style.setProperty('--venue-rating-a', '#123456');
      document.documentElement.style.setProperty('--venue-rating-a-text', '#fff');
      document.body.dataset.result = JSON.stringify([...document.querySelectorAll('.tag')].map(tag => ({ background: getComputedStyle(tag).backgroundColor, color: getComputedStyle(tag).color })));
    </script>
  </body></html>`;
  const result = Bun.spawnSync([chrome!, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', '--dump-dom', `data:text/html;charset=utf-8,${encodeURIComponent(html)}`]);
  expect(result.exitCode).toBe(0);
  const encoded = result.stdout.toString().match(/data-result="([^"]+)"/)?.[1];
  expect(encoded).toBeDefined();
  const styles = JSON.parse(encoded!.replaceAll('&quot;', '"'));
  expect(styles[0]).toEqual({ background: 'rgb(18, 52, 86)', color: 'rgb(255, 255, 255)' });
  expect(styles[1].background).toBe('rgb(244, 208, 63)');
  expect(styles[2].background).toBe('rgb(242, 157, 56)');
});
