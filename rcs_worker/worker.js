const http = require('http');
const url = require('url');
const puppeteer = require('puppeteer-core');

const sessions = new Map();
const PORT = 3055;

async function launchSession(deviceId, rawPhone) {
  if (sessions.has(deviceId)) {
    try {
      await sessions.get(deviceId).browser.close();
    } catch (e) {}
    sessions.delete(deviceId);
  }

  // Parse phone: e.g. +916000968308 or 6000968308
  let cleanPhone = (rawPhone || '').replace(/[^0-9+]/g, '');
  let fullPhone = cleanPhone;
  if (!fullPhone.startsWith('+')) {
    if (fullPhone.length === 10) fullPhone = '+91' + fullPhone;
    else if (fullPhone.startsWith('91') && fullPhone.length === 12) fullPhone = '+' + fullPhone;
    else fullPhone = '+' + fullPhone;
  }

  const session = {
    deviceId,
    phone: fullPhone,
    digits: fullPhone,
    countryCode: fullPhone.startsWith('+91') ? 'in' : 'us',
    browser: null,
    page: null,
    status: 'STARTING',
    error: null,
    message: 'Starting automated browser session on VPS...',
    lastScreenshot: null,
    createdAt: Date.now()
  };

  sessions.set(deviceId, session);

  try {
    const browser = await puppeteer.launch({
      executablePath: '/usr/bin/google-chrome-stable',
      args: [
        '--no-sandbox',
        '--disable-setuid-sandbox',
        '--disable-dev-shm-usage',
        '--disable-gpu',
        '--disable-blink-features=AutomationControlled',
        '--window-size=540,850'
      ]
    });

    session.browser = browser;
    const page = await browser.newPage();
    session.page = page;
    await page.setViewport({ width: 540, height: 850 });
    await page.setUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36');

    await page.evaluateOnNewDocument(() => {
      Object.defineProperty(navigator, 'webdriver', { get: () => false });
    });

    session.status = 'NAVIGATING';
    session.message = 'Opening Google verification portal...';

    await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2', timeout: 35000 });

    session.status = 'ENTERING_PHONE';
    session.message = 'Entering international number ' + fullPhone + '...';

    // Select country (+91 India) if country selector exists, then clear & type number
    const phoneInputSelector = 'input[type=tel]';
    await page.waitForSelector(phoneInputSelector, { timeout: 10000 });

    if (fullPhone.startsWith('+91')) {
      try {
        const dropdown = await page.$('[role="combobox"], [aria-label*="Country" i], [aria-label*="country" i]');
        if (dropdown) {
          await dropdown.click();
          await new Promise(r => setTimeout(r, 400));
          await page.evaluate(() => {
            const items = Array.from(document.querySelectorAll('[role="option"], li[data-value], [role="menuitem"]'));
            const india = items.find(el => {
              const t = (el.innerText || '').toLowerCase();
              return t.includes('india') || t.includes('+91');
            });
            if (india) india.click();
          });
          await new Promise(r => setTimeout(r, 400));
        }
      } catch (e) {}
    }

    await page.focus(phoneInputSelector);
    await page.keyboard.down('Control');
    await page.keyboard.press('KeyA');
    await page.keyboard.up('Control');
    await page.keyboard.press('Backspace');
    await page.evaluate((sel) => {
      const el = document.querySelector(sel);
      if (el) {
        el.value = '';
        el.dispatchEvent(new Event('input', { bubbles: true }));
      }
    }, phoneInputSelector);

    await page.type(phoneInputSelector, fullPhone, { delay: 45 });
    await page.evaluate((sel) => {
      const el = document.querySelector(sel);
      if (el) {
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
        el.dispatchEvent(new Event('blur', { bubbles: true }));
      }
    }, phoneInputSelector);
    await new Promise(r => setTimeout(r, 1200));

    session.status = 'SENDING_CODE';
    session.message = 'Submitting verification request to Google...';

    // Wait for Send code button to be enabled, then click
    const sendBtnSelector = 'button[jsname="n0qONc"]';
    await page.waitForSelector(sendBtnSelector, { timeout: 5000 });
    await page.waitForFunction((sel) => {
      const btn = document.querySelector(sel);
      return btn && !btn.disabled && btn.getAttribute('aria-disabled') !== 'true';
    }, { timeout: 4000 }, sendBtnSelector).catch(() => {});
    await page.click(sendBtnSelector);

    // Wait for response or captcha
    await new Promise(r => setTimeout(r, 6000));

    // Evaluate result
    const checkState = await page.evaluate(() => {
      const errorEl = document.querySelector('.dEOOab') || document.querySelector('[aria-live="assertive"]');
      const otpInput = document.querySelector('input[type=number]');
      const iframes = Array.from(document.querySelectorAll('iframe'));
      const captchaIframe = iframes.find(f => {
        const rect = f.getBoundingClientRect();
        return rect.width > 200 && rect.height > 100 && window.getComputedStyle(f).visibility !== 'hidden';
      });

      return {
        error: errorEl ? errorEl.innerText.trim() : null,
        otpUnlocked: otpInput ? !otpInput.disabled : false,
        hasVisibleCaptcha: !!captchaIframe
      };
    });

    if (checkState.error) {
      session.status = 'FAILED';
      session.error = checkState.error;
      session.message = checkState.error.includes('Check the phone number')
        ? 'Google anti-bot rejected VPS IP. Use the "Open Google Verification Portal" button below to send code directly.'
        : 'Google returned: ' + checkState.error;
    } else if (checkState.otpUnlocked) {
      session.status = 'CODE_SENT';
      session.message = 'Google verification code sent! Listening for incoming SMS...';
    } else if (checkState.hasVisibleCaptcha) {
      session.status = 'WAITING_FOR_CAPTCHA';
      session.message = 'Google requested CAPTCHA challenge. Please complete it.';
    } else {
      session.status = 'WAITING_FOR_OTP';
      session.message = 'Request submitted to Google. Listening for incoming SMS...';
    }

    // Capture screenshot
    try {
      const scr = await page.screenshot({ encoding: 'base64' });
      session.lastScreenshot = scr;
    } catch (e) {}

  } catch (err) {
    console.error('Session error:', err);
    session.status = 'FAILED';
    session.error = err.message;
    session.message = 'Worker error: ' + err.message;
  }
}

async function submitOtp(deviceId, otpCode) {
  const session = sessions.get(deviceId);
  if (!session || !session.page) {
    return { success: false, error: 'No active verification session' };
  }

  session.status = 'SUBMITTING_OTP';
  session.message = 'Auto-submitting verification code ' + otpCode + ' to Google...';

  try {
    const page = session.page;
    const otpSelector = 'input[type=number]';
    await page.waitForSelector(otpSelector, { timeout: 10000 });
    await page.click(otpSelector, { clickCount: 3 });
    await page.type(otpSelector, String(otpCode).trim(), { delay: 40 });
    await new Promise(r => setTimeout(r, 500));

    // Click Deactivate button
    const deactivateBtn = 'button[jsname="cEG4Pd"]';
    await page.waitForSelector(deactivateBtn, { timeout: 5000 });
    await page.click(deactivateBtn);

    await new Promise(r => setTimeout(r, 4500));

    const finalState = await page.evaluate(() => {
      const err = document.querySelector('.dEOOab') || document.querySelector('[aria-live="assertive"]');
      const body = document.body.innerText;
      const success = body.includes('turned off') || body.includes('deactivated') || body.includes('success');
      return {
        error: err ? err.innerText.trim() : null,
        success
      };
    });

    if (finalState.error) {
      session.status = 'FAILED';
      session.error = finalState.error;
      session.message = 'Google rejection: ' + finalState.error;
      return { success: false, error: finalState.error };
    } else {
      session.status = 'COMPLETED';
      session.message = 'RCS successfully deactivated on Google! Status restored to normal.';
      return { success: true };
    }
  } catch (e) {
    session.status = 'FAILED';
    session.error = e.message;
    session.message = 'Error submitting OTP: ' + e.message;
    return { success: false, error: e.message };
  }
}

const server = http.createServer(async (req, res) => {
  const parsed = url.parse(req.url, true);
  res.setHeader('Content-Type', 'application/json');

  if (req.method === 'POST' && parsed.pathname === '/start') {
    let body = '';
    req.on('data', chunk => body += chunk);
    req.on('end', async () => {
      try {
        const data = JSON.parse(body || '{}');
        const deviceId = data.deviceId;
        const phone = data.phoneNumber;

        if (!deviceId || !phone) {
          res.writeHead(400);
          return res.end(JSON.stringify({ error: 'Missing deviceId or phoneNumber' }));
        }

        launchSession(deviceId, phone);
        res.writeHead(200);
        res.end(JSON.stringify({ status: 'INITIATED', message: 'Verification worker started' }));
      } catch (err) {
        res.writeHead(500);
        res.end(JSON.stringify({ error: err.message }));
      }
    });
  } else if (req.method === 'POST' && parsed.pathname === '/submit-otp') {
    let body = '';
    req.on('data', chunk => body += chunk);
    req.on('end', async () => {
      try {
        const data = JSON.parse(body || '{}');
        const deviceId = data.deviceId;
        const code = data.code;
        const result = await submitOtp(deviceId, code);
        res.writeHead(result.success ? 200 : 400);
        res.end(JSON.stringify(result));
      } catch (e) {
        res.writeHead(500);
        res.end(JSON.stringify({ error: e.message }));
      }
    });
  } else if (req.method === 'GET' && parsed.pathname === '/status') {
    const deviceId = parsed.query.deviceId;
    const session = sessions.get(deviceId);
    if (!session) {
      res.writeHead(200);
      return res.end(JSON.stringify({ status: 'IDLE', message: 'No active session' }));
    }
    res.writeHead(200);
    res.end(JSON.stringify({
      status: session.status,
      message: session.message,
      error: session.error,
      hasScreenshot: !!session.lastScreenshot,
      screenshot: session.lastScreenshot
    }));
  } else if (req.method === 'POST' && parsed.pathname === '/cancel') {
    let body = '';
    req.on('data', chunk => body += chunk);
    req.on('end', async () => {
      const data = JSON.parse(body || '{}');
      const session = sessions.get(data.deviceId);
      if (session) {
        try { await session.browser.close(); } catch(e) {}
        sessions.delete(data.deviceId);
      }
      res.writeHead(200);
      res.end(JSON.stringify({ status: 'CANCELLED' }));
    });
  } else {
    res.writeHead(404);
    res.end(JSON.stringify({ error: 'Not Found' }));
  }
});

server.listen(PORT, '127.0.0.1', () => {
  console.log('RCS worker listening on 127.0.0.1:' + PORT);
});
