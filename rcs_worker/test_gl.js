const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.goto('https://messages.google.com/disable-chat?hl=en-IN&gl=IN', { waitUntil: 'networkidle2' });
  const lbText = await page.evaluate(() => {
    const selected = document.querySelector('[role= option][aria-selected=true]');
    return selected ? { val: selected.getAttribute('data-value'), text: selected.innerText.trim() } : null;
  });
  console.log('PARAM_RESULT:', JSON.stringify(lbText));
  await browser.close();
})();
