const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 800 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  const countryEl = await page.evaluate(() => {
    // Look for select or dropdown
    const select = document.querySelector('select');
    const dropdown = document.querySelector('[role= listbox], [role=combobox], [aria-haspopup=listbox]');
    const phoneInput = document.querySelector('input[type=tel]');
    const parent = phoneInput ? phoneInput.closest('form') || phoneInput.parentElement.parentElement.parentElement : null;
    return {
      hasSelect: !!select,
      selectHTML: select ? select.outerHTML.substring(0, 150) : null,
      dropdownHTML: dropdown ? dropdown.outerHTML.substring(0, 200) : null,
      parentHTML: parent ? parent.innerHTML.substring(0, 500) : null
    };
  });
  console.log('COUNTRY_EL:', JSON.stringify(countryEl, null, 2));
  await browser.close();
})();
