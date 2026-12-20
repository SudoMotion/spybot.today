const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 850 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Focus listbox
  await page.focus('[role= listbox]');
  // Type 'i' then 'n'
  await page.keyboard.press('KeyI');
  await new Promise(r => setTimeout(r, 200));
  await page.keyboard.press('KeyN');
  await new Promise(r => setTimeout(r, 200));
  await page.keyboard.press('Enter');
  await new Promise(r => setTimeout(r, 500));

  const afterKey = await page.evaluate(() => {
    const selected = document.querySelector('[role=option][aria-selected=true]');
    const input = document.querySelector('input[type=tel]');
    return {
      selectedVal: selected ? selected.getAttribute('data-value') : null,
      selectedText: selected ? selected.innerText.trim() : null
    };
  });
  console.log('KEY_RESULT:', JSON.stringify(afterKey, null, 2));

  await browser.close();
})();
