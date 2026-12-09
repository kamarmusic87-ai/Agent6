import { chromium } from "playwright";
import { readFile, rename, writeFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const projectDirectory = dirname(fileURLToPath(import.meta.url));
const settings = JSON.parse(
  await readFile(join(projectDirectory, "browser_sources.json"), "utf8")
);
const outputPath = join(projectDirectory, "browser_posts.json");
const maxTextChars = Math.max(500, Number(settings.max_text_chars) || 5000);

function platformFromUrl(value) {
  let url;
  try {
    url = new URL(value);
  } catch {
    return null;
  }
  if (url.protocol !== "https:") return null;

  const host = url.hostname.toLowerCase();
  if (
    host === "threads.com" ||
    host.endsWith(".threads.com") ||
    host === "threads.net" ||
    host.endsWith(".threads.net")
  ) return "Threads";
  if (
    (host === "instagram.com" || host.endsWith(".instagram.com")) &&
    /^\/(?:p|reel|tv)\//.test(url.pathname)
  ) return "Instagram";
  if (
    (host === "linkedin.com" || host.endsWith(".linkedin.com")) &&
    (url.pathname.includes("/posts/") ||
      url.pathname.includes("/feed/update/") ||
      url.pathname.includes("/jobs/view/"))
  ) {
    return "LinkedIn";
  }
  if (
    (host === "projects.co.id" || host.endsWith(".projects.co.id")) &&
    url.pathname.includes("/public/browse_projects/")
  ) return "Projects.co.id";
  if (host === "sribu.com" || host.endsWith(".sribu.com")) return "Sribu";
  if (
    (host === "upwork.com" || host.endsWith(".upwork.com")) &&
    (url.pathname.includes("/jobs/") || url.pathname.includes("/freelance-jobs/"))
  ) return "Upwork";
  if (
    (host === "freelancer.com" || host.endsWith(".freelancer.com")) &&
    url.pathname.includes("/projects/")
  ) return "Freelancer";
  if (
    (host === "x.com" || host.endsWith(".x.com")) &&
    /\/(?:[^/]+\/)?status\/\d+/.test(url.pathname)
  ) {
    return "X";
  }
  return null;
}

function unwrapGoogleUrl(value) {
  try {
    const url = new URL(value);
    if (
      (url.hostname === "google.com" || url.hostname === "www.google.com") &&
      url.pathname === "/url"
    ) {
      const target = url.searchParams.get("url") || url.searchParams.get("q");
      if (target) return target;
    }
  } catch {
    return value;
  }
  return value;
}

function trimText(value, limit = maxTextChars) {
  return String(value || "").replace(/\s+/g, " ").trim().slice(0, limit);
}

function delay(milliseconds) {
  return new Promise((resolve) => setTimeout(resolve, milliseconds));
}

function hasAutomatedTrafficChallenge(text) {
  return /unusual traffic|automated queries|captcha|verify you are human|robot check/i.test(
    text
  );
}

async function openEdge() {
  return chromium.launch({
    channel: "msedge",
    headless: false
  });
}

async function scanGoogleAndPosts(context) {
  const page = context.pages()[0] || (await context.newPage());
  const foundByUrl = new Map();
  const searchLimit = Math.max(1, Number(settings.max_searches_per_run) || 33);
  const resultsPerSearch = Math.max(1, Number(settings.results_per_search) || 5);
  const rateLimitMs = Math.max(1000, Number(settings.rate_limit_ms) || 1200);
  const maxCandidates = Math.max(
    1,
    Number(settings.max_candidates_per_run) || 30
  );
  const searchPairs = settings.keywords.flatMap((keyword) =>
    settings.sites.map((site) => ({ keyword, site }))
  );
  if (searchPairs.length === 0) {
    throw new Error("browser_sources.json harus memiliki setidaknya satu keyword dan satu sumber.");
  }
  const searchCountLimit = Math.min(searchLimit, searchPairs.length);
  const runSlot = Math.floor(Date.now() / (2 * 60 * 60 * 1000));
  const firstSearchIndex = (runSlot * searchCountLimit) % searchPairs.length;
  const scheduledSearches = Array.from(
    { length: searchCountLimit },
    (_, index) => searchPairs[(firstSearchIndex + index) % searchPairs.length]
  );
  let searchCount = 0;
  let lastNavigationAt = 0;

  async function navigate(url) {
    const wait = rateLimitMs - (Date.now() - lastNavigationAt);
    if (lastNavigationAt > 0 && wait > 0) await delay(wait);
    await page.goto(url, {
      waitUntil: "domcontentloaded",
      timeout: 30000
    });
    lastNavigationAt = Date.now();
    await page.waitForTimeout(500);
  }

  for (const { site, keyword } of scheduledSearches) {
    if (foundByUrl.size >= maxCandidates) break;
    const query = `${site.query} "${keyword}" ${settings.location_query}`;
    const searchUrl = new URL(settings.google_search_url);
    searchUrl.searchParams.set("q", query);
    searchUrl.searchParams.set("tbs", "qdr:d");
    searchUrl.searchParams.set("num", String(resultsPerSearch));
    searchUrl.searchParams.set("hl", "id");
    searchUrl.searchParams.set("gl", "id");

    await navigate(searchUrl.toString());
    searchCount++;

    const pageText = await page.locator("body").innerText({ timeout: 10000 });
    if (hasAutomatedTrafficChallenge(pageText)) {
      throw new Error(
        "Google menampilkan pemeriksaan traffic otomatis. Scan dihentikan; tidak ada challenge yang dilewati."
      );
    }

    const searchResults = await page.locator("a").evaluateAll((anchors) =>
      anchors.flatMap((anchor) => {
        const heading = anchor.querySelector("h3");
        if (!heading) return [];
        const container =
          anchor.closest("div.MjjYud") || anchor.parentElement?.parentElement;
        return [
          {
            url: anchor.href,
            title: heading.innerText.trim(),
            snippet: (container?.innerText || "").trim()
          }
        ];
      })
    );

    for (const result of searchResults) {
      const postUrl = unwrapGoogleUrl(result.url);
      const platform = platformFromUrl(postUrl);
      if (platform !== site.platform || foundByUrl.has(postUrl)) continue;
      const rawText = trimText(
        `Judul: ${result.title}\nCuplikan Google: ${result.snippet}`
      );
      if (!rawText) continue;

      foundByUrl.set(postUrl, {
        post_url: postUrl,
        platform,
        raw_text: rawText
      });
      if (foundByUrl.size >= maxCandidates) break;
    }
    console.log(
      `Google Search ${searchCount}/${searchCountLimit}: ${site.platform} — ${keyword}`
    );
  }

  const posts = [...foundByUrl.values()];
  const maxPostPages = Math.min(
    posts.length,
    Math.max(0, Number(settings.max_post_pages_per_run) || 15)
  );
  for (const post of posts.slice(0, maxPostPages)) {
    try {
      await navigate(post.post_url);
      const finalUrl = page.url();
      const finalPlatform = platformFromUrl(finalUrl);
      if (finalPlatform !== post.platform) {
        console.warn(
          `Halaman ${post.platform} meminta akses/login; cuplikan Google dipakai.`
        );
        continue;
      }

      const bodyText = await page.locator("body").innerText({ timeout: 10000 });
      if (hasAutomatedTrafficChallenge(bodyText)) {
        console.warn(
          `Halaman ${post.platform} menampilkan challenge; cuplikan Google dipakai tanpa melewati challenge.`
        );
        continue;
      }

      const visibleText = trimText(bodyText);
      if (visibleText.length > 100) {
        post.raw_text = trimText(
          `${post.raw_text}\nTeks halaman yang terlihat:\n${visibleText}`
        );
      }
    } catch (error) {
      console.warn(
        `Tidak dapat membaca halaman ${post.platform}; cuplikan Google dipakai: ${error.message}`
      );
    }
  }

  return posts;
}

let browser;
try {
  await writeFile(outputPath, "[]\n", "utf8");
  browser = await openEdge();
  const context = await browser.newContext({
    viewport: { width: 1360, height: 900 },
    acceptDownloads: false
  });
  const posts = await scanGoogleAndPosts(context);
  const temporaryPath = `${outputPath}.${process.pid}.tmp`;
  await writeFile(temporaryPath, `${JSON.stringify(posts, null, 2)}\n`, "utf8");
  await rename(temporaryPath, outputPath);
  console.log(`Browser Agent menyimpan ${posts.length} postingan kandidat.`);
} catch (error) {
  console.error(`Browser Agent gagal: ${error.message}`);
  process.exitCode = 1;
} finally {
  if (browser) await browser.close();
}
