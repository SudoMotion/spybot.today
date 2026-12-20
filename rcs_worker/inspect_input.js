const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });
  const inputsInfo = await page.evaluate(() => {
    return Array.from(document.querySelectorAll('input')).map(i => ({
      outerHTML: i.outerHTML,
      type: i.type,
      id: i.id,
      name: i.name,
      jsname: i.getAttribute('jsname'),
      ariaLabel: i.getAttribute('aria-label')
    }));
  });
  console.log('INPUTS_INFO:', JSON.stringify(inputsInfo, null, 2));
  await browser.close();
})();
