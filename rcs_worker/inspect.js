const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 800 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  const structure = await page.evaluate(() => {
    const buttons = Array.from(document.querySelectorAll('button')).map(b => ({
      text: b.innerText.trim(),
      jsname: b.getAttribute('jsname'),
      disabled: b.disabled,
      cls: b.className
    }));
    const iframes = Array.from(document.querySelectorAll('iframe')).map(f => ({
      title: f.title,
      src: f.src,
      name: f.name
    }));
    const phoneInput = document.querySelector('input[type=" tel\]');
 return {
 buttons,
 iframes,
 hasPhoneInput: !!phoneInput,
 phoneInputClass: phoneInput ? phoneInput.className : null
 };
 });
 console.log('STRUCTURE:', JSON.stringify(structure, null, 2));
 await browser.close();
})();
