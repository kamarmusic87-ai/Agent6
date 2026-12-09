import { readFile, rename, unlink, writeFile } from "node:fs/promises";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import process from "node:process";

const projectDirectory = join(fileURLToPath(new URL(".", import.meta.url)));
const credentialsPath = join(projectDirectory, "credentials.local.json");

async function loadExistingCredentials() {
  try {
    const raw = await readFile(credentialsPath, "utf8");
    const parsed = JSON.parse(raw);
    if (!parsed || typeof parsed !== "object" || Array.isArray(parsed)) {
      throw new Error("format harus berupa JSON object");
    }
    return parsed;
  } catch (error) {
    if (error.code === "ENOENT") return {};
    throw new Error(`Tidak dapat membaca credentials.local.json: ${error.message}`);
  }
}

function promptLine(label, { secret = false } = {}) {
  if (secret && (!process.stdin.isTTY || typeof process.stdin.setRawMode !== "function")) {
    throw new Error("Jalankan task ini di Integrated Terminal VS Code agar input secret dapat disembunyikan.");
  }

  process.stdout.write(label);
  if (secret) process.stdin.setRawMode(true);
  process.stdin.resume();

  return new Promise((resolve, reject) => {
    let value = "";
    let finished = false;

    const finish = (cancelled = false) => {
      if (finished) return;
      finished = true;
      process.stdin.off("data", onData);
      if (secret) process.stdin.setRawMode(false);
      process.stdout.write("\n");
      process.stdin.pause();
      if (cancelled) {
        reject(new Error("Konfigurasi dibatalkan."));
      } else {
        resolve(value);
      }
    };

    const onData = (chunk) => {
      for (const character of chunk.toString("utf8")) {
        if (character === "\u0003") {
          finish(true);
          return;
        }
        if (character === "\r" || character === "\n") {
          finish();
          return;
        }
        if (character === "\u007f" || character === "\b") {
          if (value.length > 0) {
            value = value.slice(0, -1);
            if (secret) process.stdout.write("\b \b");
          }
          continue;
        }
        value += character;
        if (secret) process.stdout.write("*");
      }
    };

    process.stdin.on("data", onData);
  });
}

function getSecretValue(previous, label) {
  const suffix = previous
    ? " (sudah tersimpan; Enter=pertahankan, '-'=hapus): "
    : " (Enter untuk kosong): ";
  return promptLine(label + suffix, { secret: true }).then((entered) => {
    if (entered === "") return previous || "";
    return entered === "-" ? "" : entered;
  });
}

async function chooseAiProvider(previousProvider) {
  const defaultProvider = previousProvider === "openai" ? "openai" : "gemini";
  while (true) {
    const entered = (await promptLine(
      `Provider AI [gemini/openai] (${defaultProvider}): `
    )).trim().toLowerCase();
    const provider = entered || defaultProvider;
    if (provider === "gemini" || provider === "openai") return provider;
    console.log("Pilih hanya 'gemini' atau 'openai'.");
  }
}

async function getRssFeedUrls(previousUrls) {
  const previous = Array.isArray(previousUrls) ? previousUrls : [];
  const prompt = previous.length > 0
    ? `RSS feed URL Google Alerts tersimpan: ${previous.length}. Enter=pertahankan, '-'=hapus, atau masukkan URL baru yang dipisahkan titik koma: `
    : "URL RSS Google Alerts (boleh kosong; beberapa URL pisahkan dengan titik koma): ";
  const entered = await promptLine(prompt, { secret: true });

  if (entered === "") return previous;
  if (entered === "-") return [];
  return entered
    .split(";")
    .map((url) => url.trim())
    .filter(Boolean);
}

async function saveCredentials(credentials) {
  const temporaryPath = `${credentialsPath}.${process.pid}.tmp`;
  try {
    await writeFile(temporaryPath, `${JSON.stringify(credentials, null, 2)}\n`, {
      encoding: "utf8",
      mode: 0o600
    });
    await rename(temporaryPath, credentialsPath);
  } catch (error) {
    await unlink(temporaryPath).catch(() => {});
    throw error;
  }
}

try {
  const previous = await loadExistingCredentials();
  console.log("Konfigurasi disimpan lokal; input secret ditampilkan sebagai tanda *.");
  const aiProvider = await chooseAiProvider(previous.ai_provider);
  const geminiApiKey = await getSecretValue(previous.gemini_api_key, "Gemini API key");
  const openaiApiKey = await getSecretValue(previous.openai_api_key, "OpenAI API key opsional");
  const telegramBotToken = await getSecretValue(previous.telegram_bot_token, "Telegram Bot Token");
  const telegramChatId = await getSecretValue(previous.telegram_chat_id, "Telegram Chat ID");
  const threadsAccessToken = await getSecretValue(
    previous.threads_access_token,
    "Threads API Access Token opsional (izin threads_keyword_search)"
  );
  const braveSearchApiKey = await getSecretValue(
    previous.brave_search_api_key,
    "Brave Search API key opsional"
  );
  const googleAlertsRssUrls = await getRssFeedUrls(previous.google_alerts_rss_urls);

  const selectedAiKey = aiProvider === "openai" ? openaiApiKey : geminiApiKey;
  if (!selectedAiKey || !telegramBotToken || !telegramChatId) {
    throw new Error("Provider AI terpilih, Telegram Bot Token, dan Telegram Chat ID wajib diisi.");
  }

  await saveCredentials({
    ai_provider: aiProvider,
    gemini_api_key: geminiApiKey,
    openai_api_key: openaiApiKey,
    telegram_bot_token: telegramBotToken,
    telegram_chat_id: telegramChatId,
    threads_access_token: threadsAccessToken,
    brave_search_api_key: braveSearchApiKey,
    google_alerts_rss_urls: googleAlertsRssUrls
  });
  console.log("Konfigurasi berhasil disimpan ke credentials.local.json.");
  console.log("Nilai secret tidak ditampilkan. Lanjutkan dengan menjalankan run_agent.php.");
} catch (error) {
  console.error(error.message);
  process.exitCode = 1;
}
