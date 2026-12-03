#!/usr/bin/env python3
"""Phone speed check that works where Lighthouse cannot (Hostinger's CDN answers Lighthouse with 403).

Loads each page in Chromium as a mid-range phone on a slow connection (412x823, 4x CPU slowdown,
1.6 Mbps, 150 ms latency, cache off), three times, and prints the medians: time to first byte,
first paint, largest paint (LCP), load, blocking time, layout shift (CLS), weight and requests.
With --why it also names the LCP element and every element that moved (CLS sources), which is how
Flemington's 0.654 CLS was traced to a no-JavaScript menu sitting open until its script ran.

  pip install playwright && python3 -m playwright install chromium
  python3 tests/perf.py https://client.com / /services/ /contact/
  python3 tests/perf.py https://client.com / --why

Targets (Google's "good"): LCP under 2.5 s, CLS under 0.1, blocking time under 200 ms. These are
lab numbers on a throttled phone; compare before and after a change on the same machine.
"""
import argparse
import asyncio
import json
import statistics

from playwright.async_api import async_playwright

UA = "Mozilla/5.0 (Linux; Android 11; Pixel 5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Mobile Safari/537.36"
INIT = """
window.__m = {lcp: 0, cls: 0, tbt: 0, el: '', shifts: []};
new PerformanceObserver(l => { for (const e of l.getEntries()) { window.__m.lcp = e.startTime; window.__m.el = e.element ? e.element.outerHTML.slice(0, 160) : (e.url || ''); } }).observe({type: 'largest-contentful-paint', buffered: true});
new PerformanceObserver(l => { for (const e of l.getEntries()) { if (e.hadRecentInput) continue; window.__m.cls += e.value;
  window.__m.shifts.push({at: Math.round(e.startTime), value: +e.value.toFixed(3), moved: e.sources.map(s => { const n = s.node; const name = n && n.nodeType === 1 ? n.tagName.toLowerCase() + (n.id ? '#' + n.id : '') + (typeof n.className === 'string' && n.className ? '.' + n.className.trim().split(/\\s+/).slice(0, 2).join('.') : '') : (n ? n.nodeName : '?'); return name + ' y ' + Math.round(s.previousRect.y) + '->' + Math.round(s.currentRect.y); })}); } }).observe({type: 'layout-shift', buffered: true});
new PerformanceObserver(l => { for (const e of l.getEntries()) window.__m.tbt += Math.max(0, e.duration - 50); }).observe({type: 'longtask', buffered: true});
"""


async def measure(browser, url):
    ctx = await browser.new_context(viewport={"width": 412, "height": 823}, user_agent=UA, device_scale_factor=2, is_mobile=True, has_touch=True)
    page = await ctx.new_page()
    await page.add_init_script(INIT)
    cdp = await ctx.new_cdp_session(page)
    await cdp.send("Network.enable")
    await cdp.send("Network.setCacheDisabled", {"cacheDisabled": True})
    await cdp.send("Network.emulateNetworkConditions", {"offline": False, "latency": 150, "downloadThroughput": 1.6 * 1024 * 1024 / 8, "uploadThroughput": 750 * 1024 / 8})
    await cdp.send("Emulation.setCPUThrottlingRate", {"rate": 4})
    total = {"bytes": 0, "requests": 0}

    def done(e):
        total["bytes"] += e.get("encodedDataLength", 0)
        total["requests"] += 1

    cdp.on("Network.loadingFinished", done)
    resp = await page.goto(url, wait_until="load", timeout=120000)
    await page.wait_for_timeout(2500)
    m = await page.evaluate("() => { const n = performance.getEntriesByType('navigation')[0]; const f = performance.getEntriesByName('first-contentful-paint')[0]; return {...window.__m, fcp: f ? f.startTime : 0, ttfb: n.responseStart, load: n.loadEventEnd}; }")
    m.update(kb=total["bytes"] / 1024, requests=total["requests"], status=resp.status if resp else 0)
    await ctx.close()
    return m


async def main():
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("site", help="https://client.com")
    ap.add_argument("paths", nargs="*", default=["/"])
    ap.add_argument("--runs", type=int, default=3)
    ap.add_argument("--why", action="store_true", help="print the LCP element and what moved")
    ap.add_argument("--json", help="also save the medians to this file")
    a = ap.parse_args()
    out = {}
    async with async_playwright() as pw:
        browser = await pw.chromium.launch()
        for path in a.paths:
            runs = [await measure(browser, a.site.rstrip("/") + path) for _ in range(a.runs)]
            num = [k for k, v in runs[0].items() if isinstance(v, (int, float))]
            med = {k: statistics.median(r[k] for r in runs) for k in num}
            out[path] = med
            flag = "  <- CLS over 0.1" if med["cls"] > 0.1 else ""
            print(f"{path:28} {int(med['status'])}  TTFB {med['ttfb']:.0f}ms  FCP {med['fcp']:.0f}  LCP {med['lcp']:.0f}  load {med['load']:.0f}  TBT {med['tbt']:.0f}  CLS {med['cls']:.3f}  {med['kb']:.0f} KB  {med['requests']:.0f} req{flag}")
            if a.why:
                print("    LCP:", runs[-1]["el"])
                for s in runs[-1]["shifts"]:
                    print(f"    shift {s['value']} at {s['at']}ms:", "; ".join(s["moved"]))
        await browser.close()
    if a.json:
        json.dump(out, open(a.json, "w"), indent=1)


asyncio.run(main())
