import { test, expect, type Browser, type Page, type Request } from '@playwright/test';
import { execFileSync } from 'node:child_process';

/**
 * Routes d'écriture du tableau de bord protégées par jeton CSRF (Redmine #73018).
 *
 * 1. Administrateur : suppression d'un contenu depuis la liste des contenus et
 *    d'un terme depuis la liste des termes ; la requête d'écriture porte
 *    l'en-tête X-CSRF-Token (bibliothèque vactory_dashboard/csrf-fetch) et la
 *    donnée disparaît de la base.
 * 2. Requêtes d'écriture de la session administrateur sans en-tête
 *    X-CSRF-Token : 403, rien n'est supprimé ; déconnexion en GET : 405, la
 *    session reste ouverte.
 * 3. Compte qui peut seulement créer des termes : pas de bouton de suppression,
 *    et la suppression ou l'édition d'un terme, avec le jeton, est refusée
 *    (403), le terme reste.
 *
 * Données préparées par fixtures/setup.php (run.sh), retirées par cleanup.php.
 */

type Setup = {
  nodes: Record<'to-delete' | 'kept', { id: number; title: string }>;
  terms: Record<'to-delete' | 'protected', { id: number; name: string }>;
};

const setup: Setup = JSON.parse(process.env.E2E_SETUP || 'null');
const adminState = process.env.E2E_STORAGE_STATE_ADMIN ? JSON.parse(process.env.E2E_STORAGE_STATE_ADMIN) : undefined;
const creatorState = process.env.E2E_STORAGE_STATE_TERM_CREATOR ? JSON.parse(process.env.E2E_STORAGE_STATE_TERM_CREATOR) : undefined;

function drush(args: string[]): string {
  const cmd = process.env.E2E_DRUSH;
  if (!cmd) throw new Error('E2E_DRUSH manquant : lancer par ./run.sh <instance>.');
  const [bin, ...pre] = cmd.split(' ').filter(Boolean);
  return execFileSync(bin, [...pre, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

function exists(entityType: 'node' | 'taxonomy_term', id: number): boolean {
  const out = drush(['php:eval', `echo \\Drupal::entityTypeManager()->getStorage('${entityType}')->load(${id}) ? 'yes' : 'no';`]);
  return out.split('\n').pop() === 'yes';
}

async function shot(page: Page, testInfo: any, name: string) {
  const file = testInfo.outputPath(`${name}.png`);
  await page.screenshot({ path: file, fullPage: true });
  await testInfo.attach(name, { path: file, contentType: 'image/png' });
}

/**
 * Erreurs JS connues, antérieures à #73018 (aussi sur main), limitées aux pages
 * où elles sont vues : signalées dans le rapport, sans faire échouer le test.
 * - Onglet des catégories de la liste des contenus : `terms[0].edit` lu sur une
 *   liste de termes vide (templates/content-types/_components/categories.html.twig).
 *   À suivre dans un ticket (voir la PR #223).
 */
const KNOWN_JS_ERRORS: { path: RegExp; message: RegExp }[] = [
  { path: /\/admin\/dashboard\/content-types\//, message: /reading 'edit'/ },
];

/** Page du tableau de bord ; toute erreur JS non attrapée et non connue fait échouer le test. */
async function dashboardPage(browser: Browser, state: any) {
  const context = await browser.newContext({ ignoreHTTPSErrors: true, storageState: state });
  const page = await context.newPage();
  const jsErrors: string[] = [];
  page.on('pageerror', (e) => {
    const path = new URL(page.url()).pathname;
    const known = KNOWN_JS_ERRORS.some((k) => k.path.test(path) && k.message.test(e.message));
    if (known) {
      test.info().annotations.push({ type: 'erreur JS connue', description: `${path} : ${e.message}` });
      console.warn(`[erreur JS connue] ${path} : ${e.message}`);
      return;
    }
    jsErrors.push(`${path} : ${e.message}`);
  });
  return { context, page, jsErrors };
}

/** Jeton de la session, comme la bibliothèque le lit. */
async function sessionToken(page: Page): Promise<string> {
  const res = await page.request.get('/session/token');
  expect(res.status()).toBe(200);
  return res.text();
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(() => {
  expect(setup, 'E2E_SETUP manquant : lancer par ./run.sh <instance>.').toBeTruthy();
});

test('administrateur : suppression d\'un contenu depuis la liste, avec le jeton', async ({ browser }, testInfo) => {
  const { context, page, jsErrors } = await dashboardPage(browser, adminState);
  const node = setup.nodes['to-delete'];

  await page.goto('/en/admin/dashboard/content-types/e2e_dashboard');
  const row = page.getByRole('row', { name: node.title });
  await expect(row).toBeVisible();
  expect(await page.evaluate(() => (window.fetch as any).vactoryDashboardCsrf === true), 'fetch enveloppé par csrf-fetch').toBe(true);
  await shot(page, testInfo, '01-liste-contenus');

  await row.locator('button').last().click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();
  const [request] = await Promise.all([
    page.waitForRequest((r: Request) => r.method() === 'POST' && r.url().includes('/delete/items')),
    dialog.getByRole('button', { name: 'Supprimer' }).click(),
  ]);
  const response = await request.response();
  expect(request.headers()['x-csrf-token'], 'en-tête X-CSRF-Token envoyé').toBeTruthy();
  expect(response?.status()).toBe(200);
  await expect(row).toHaveCount(0);
  await expect(page.getByRole('row', { name: setup.nodes.kept.title })).toBeVisible();
  await shot(page, testInfo, '02-contenu-supprime');

  expect(exists('node', node.id), 'contenu supprimé en base').toBe(false);
  expect(exists('node', setup.nodes.kept.id)).toBe(true);
  expect(jsErrors, 'erreurs JavaScript').toEqual([]);
  await context.close();
});

test('administrateur : suppression d\'un terme depuis la liste, avec le jeton', async ({ browser }, testInfo) => {
  const { context, page, jsErrors } = await dashboardPage(browser, adminState);
  const term = setup.terms['to-delete'];

  await page.goto('/en/admin/dashboard/taxonomy/e2e_dashboard');
  const row = page.getByRole('row', { name: term.name });
  await expect(row).toBeVisible();
  await shot(page, testInfo, '03-liste-termes');

  await row.locator('button').last().click();
  const confirm = page.getByRole('button', { name: 'Confirmer' });
  await expect(confirm).toBeVisible();
  const [request] = await Promise.all([
    page.waitForRequest((r: Request) => r.method() === 'POST' && r.url().includes('/settings/e2e_dashboard/delete')),
    confirm.click(),
  ]);
  const response = await request.response();
  expect(request.headers()['x-csrf-token'], 'en-tête X-CSRF-Token envoyé').toBeTruthy();
  expect(response?.status()).toBe(200);
  await expect(row).toHaveCount(0);
  await shot(page, testInfo, '04-terme-supprime');

  expect(exists('taxonomy_term', term.id), 'terme supprimé en base').toBe(false);
  expect(exists('taxonomy_term', setup.terms.protected.id)).toBe(true);
  expect(jsErrors, 'erreurs JavaScript').toEqual([]);
  await context.close();
});

test('session administrateur : écriture sans jeton refusée, déconnexion en GET refusée', async ({ browser }) => {
  const { context, page } = await dashboardPage(browser, adminState);
  const kept = setup.nodes.kept;
  const term = setup.terms.protected;
  const json = { 'Content-Type': 'application/json' };

  const nodeDelete = await page.request.post('/en/admin/dashboard/e2e_dashboard/delete/items', {
    headers: json, data: { nodeIds: [kept.id] },
  });
  expect(nodeDelete.status(), 'suppression de contenus sans jeton').toBe(403);

  const termDelete = await page.request.post('/en/admin/dashboard/settings/e2e_dashboard/delete', {
    headers: json, data: { ids: [term.id] },
  });
  expect(termDelete.status(), 'suppression de termes sans jeton').toBe(403);

  const clearCache = await page.request.post('/en/admin/dashboard/clear-cache', { headers: json });
  expect(clearCache.status(), 'vidage du cache sans jeton').toBe(403);

  const logout = await page.request.get('/en/api/vactory-dashboard/logout');
  expect(logout.status(), 'déconnexion en GET').toBe(405);

  // Avec le jeton, la même session écrit : le refus vient bien de l'en-tête.
  const withToken = await page.request.post('/en/admin/dashboard/clear-cache', {
    headers: { ...json, 'X-CSRF-Token': await sessionToken(page) },
  });
  expect(withToken.status(), 'vidage du cache avec jeton').toBe(200);

  const stillLogged = await page.goto('/en/admin/dashboard');
  expect(stillLogged?.status(), 'session toujours ouverte').toBe(200);
  expect(exists('node', kept.id)).toBe(true);
  expect(exists('taxonomy_term', term.id)).toBe(true);
  await context.close();
});

test('créateur de termes : ni suppression ni édition d\'un terme, même avec le jeton', async ({ browser }, testInfo) => {
  const { context, page, jsErrors } = await dashboardPage(browser, creatorState);
  const term = setup.terms.protected;

  await page.goto('/en/admin/dashboard/taxonomy/e2e_dashboard');
  const row = page.getByRole('row', { name: term.name });
  await expect(row).toBeVisible();
  await expect(row.locator('button'), 'pas de bouton de suppression').toHaveCount(0);
  await shot(page, testInfo, '05-createur-liste-termes');

  // Appels faits depuis la page, par le fetch enveloppé : le jeton est envoyé,
  // seul le contrôle d'accès du terme refuse.
  const results = await page.evaluate(async (id) => {
    const json = { 'Content-Type': 'application/json' };
    const del = await fetch('/en/admin/dashboard/settings/e2e_dashboard/delete', {
      method: 'POST', headers: json, body: JSON.stringify({ ids: [id] }),
    });
    const edit = await fetch('/en/admin/dashboard/settings/taxonomies/e2e_dashboard/edit', {
      method: 'PUT', headers: json, body: JSON.stringify({ id, name: 'e2e renamed' }),
    });
    return { del: del.status, edit: edit.status };
  }, term.id);
  expect(results.del, 'suppression d\'un terme par le créateur').toBe(403);
  expect(results.edit, 'édition d\'un terme par le créateur').toBe(403);

  expect(exists('taxonomy_term', term.id), 'terme toujours en base').toBe(true);
  const name = drush(['php:eval', `echo \\Drupal\\taxonomy\\Entity\\Term::load(${term.id})->label();`]).split('\n').pop();
  expect(name, 'nom du terme inchangé').toBe(term.name);
  expect(jsErrors, 'erreurs JavaScript').toEqual([]);
  await context.close();
});
