import { chromium, type FullConfig } from '@playwright/test';

/**
 * Connexion des deux comptes par lien à usage unique (drush uli).
 *
 * Les liens arrivent par variables d'environnement (run.sh les lit dans
 * `stack uli` et ne les écrit nulle part). La connexion se fait ici, sans trace
 * ni vidéo ; les sessions passent aux tests par la mémoire du processus.
 */
async function login(baseURL: string, loginUrl: string): Promise<string> {
  const browser = await chromium.launch();
  const context = await browser.newContext({ ignoreHTTPSErrors: true, baseURL });
  const page = await context.newPage();
  await page.goto(loginUrl);
  await page.waitForLoadState('networkidle');
  const res = await page.goto('/en/admin/dashboard/taxonomy/e2e_dashboard');
  if (!res || res.status() !== 200) {
    await browser.close();
    throw new Error(`Connexion par lien à usage unique refusée (statut ${res?.status()}).`);
  }
  const state = JSON.stringify(await context.storageState());
  await browser.close();
  return state;
}

export default async function globalSetup(config: FullConfig) {
  const baseURL = config.projects[0].use.baseURL as string;
  const admin = process.env.E2E_LOGIN_URL_ADMIN;
  const creator = process.env.E2E_LOGIN_URL_TERM_CREATOR;
  if (!admin || !creator) {
    throw new Error('Liens de connexion manquants : lancer par ./run.sh <instance>.');
  }
  delete process.env.E2E_LOGIN_URL_ADMIN;
  delete process.env.E2E_LOGIN_URL_TERM_CREATOR;
  process.env.E2E_STORAGE_STATE_ADMIN = await login(baseURL, admin);
  process.env.E2E_STORAGE_STATE_TERM_CREATOR = await login(baseURL, creator);
}
