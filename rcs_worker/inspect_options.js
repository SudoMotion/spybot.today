const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 800 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  const options = await page.evaluate(() => {
    const listbox = document.querySelector('[role=" listbox\]');
 const items = Array.from(document.querySelectorAll('[role=\option\]')).map(opt => ({
 text: opt.innerText.trim(),
 val: opt.getAttribute('data-value'),
 jsname: opt.getAttribute('jsname')
 }));
 return {
 listboxAriaLabel: listbox ? listbox.getAttribute('aria-label') : null,
 totalOptions: items.length,
 india: items.find(i => i.text.includes('India'))
 };
 });
 console.log('OPTIONS_INFO:', JSON.stringify(options, null, 2));
 await browser.close();
})();
