import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { newSignedInContext } from './support/auth';

// Runs against the MySQL test engine (docker-compose.test.yml); skipped when it isn't up.
test.describe.configure({ mode: 'serial' });

const MYSQL = {
    host: process.env.TEST_MYSQL_HOST ?? '127.0.0.1',
    port: process.env.TEST_MYSQL_PORT ?? '3307',
    user: process.env.TEST_MYSQL_USERNAME ?? 'root',
    password: process.env.TEST_MYSQL_PASSWORD ?? 'secret',
};
const FIRST = 'e2e_actions';
const SECOND = 'e2e_actions_2';
const NAME = 'Actions MySQL server';

/** Runs SQL on the MySQL test server through PHP's PDO (the e2e toolchain has no MySQL client). */
function mysql(sql: string): void {
    execFileSync(
        'php',
        [
            '-r',
            `$p = new PDO('mysql:host=${MYSQL.host};port=${MYSQL.port}', '${MYSQL.user}', getenv('E2E_MYSQL_PASSWORD'));
         foreach (explode(';;', getenv('E2E_SQL')) as $s) { if (trim($s) !== '') $p->exec($s); }`,
        ],
        {
            env: {
                ...process.env,
                E2E_MYSQL_PASSWORD: MYSQL.password,
                E2E_SQL: sql,
            },
            stdio: ['ignore', 'ignore', 'pipe'],
        },
    );
}

function available(): boolean {
    try {
        mysql('SELECT 1');
        return true;
    } catch {
        return false;
    }
}

const cleanup = () =>
    mysql(
        [
            `DROP DATABASE IF EXISTS ${FIRST}`,
            `DROP DATABASE IF EXISTS ${SECOND}`,
        ].join(';;'),
    );

let context: BrowserContext;
let page: Page;
let connectionPath = '';

test.beforeAll(async ({ browser }) => {
    test.skip(!available(), 'MySQL test server is not running');
    cleanup();
    ({ context, page } = await newSignedInContext(browser));
});

test.afterAll(async () => {
    await context?.close();
    if (available()) cleanup();
});

test('saves a server-level MySQL connection', async () => {
    await page.goto('/connections/create');
    await page.getByLabel('Name', { exact: true }).fill(NAME);
    await page.getByLabel('Engine').selectOption('mysql');
    await page.getByLabel('Host', { exact: true }).fill(MYSQL.host);
    await page.getByLabel('Port', { exact: true }).fill(MYSQL.port);
    await page.getByLabel('Username', { exact: true }).fill(MYSQL.user);
    await page.getByLabel('Password', { exact: true }).fill(MYSQL.password);
    await page.getByRole('button', { name: 'Add connection' }).click();
    await expect(page).toHaveURL(/\/connections$/);

    const link = page.getByRole('link', { name: `Open ${NAME}` });
    connectionPath = (await link.getAttribute('href')) ?? '';
    expect(connectionPath).toMatch(/^\/c\/\d+$/);
});

test('creates a database and opens its workspace', async () => {
    await page.goto(connectionPath);
    await page.getByRole('button', { name: 'New database' }).first().click();
    const dialog = page.getByRole('dialog', { name: 'New database' });
    await dialog.getByLabel('Name').fill(FIRST);
    await expect(dialog).toContainText(`CREATE DATABASE \`${FIRST}\``);
    await dialog.getByRole('button', { name: 'Create' }).click();

    await expect(page).toHaveURL(`${connectionPath}/${FIRST}`);
    await expect(
        page.getByRole('button', { name: new RegExp(`Database: ${FIRST}`) }),
    ).toBeVisible();
});

test('offers New database in the switcher', async () => {
    await page
        .getByRole('button', { name: new RegExp(`Database: ${FIRST}`) })
        .click();
    await expect(
        page.getByRole('menuitem', { name: 'New database…' }),
    ).toBeVisible();
    await page.keyboard.press('Escape');
});

test('renames the database from the databases page', async () => {
    await page.goto(connectionPath);
    await page.getByRole('button', { name: `Actions for ${FIRST}` }).click();
    await page.getByRole('menuitem', { name: 'Rename…' }).click();
    const dialog = page.getByRole('dialog', { name: `Rename ${FIRST}` });
    await dialog.getByLabel('New name').fill(SECOND);
    const rename = dialog.getByRole('button', { name: 'Rename', exact: true });
    await expect(rename).toBeEnabled();
    await rename.click();

    const list = page.getByRole('list', { name: 'Databases' });
    await expect(
        list.getByRole('link', { name: new RegExp(`${SECOND}`) }),
    ).toBeVisible();
    await expect(list.getByText(FIRST, { exact: true })).toHaveCount(0);
});

test('drops the database after typing its name', async () => {
    await page.getByRole('button', { name: `Actions for ${SECOND}` }).click();
    await page.getByRole('menuitem', { name: 'Drop…' }).click();
    const dialog = page.getByRole('dialog', { name: `Drop ${SECOND}` });
    const drop = dialog.getByRole('button', { name: 'Drop database' });
    await expect(drop).toBeDisabled();
    await dialog.getByRole('textbox').fill(SECOND);
    await expect(drop).toBeEnabled();
    await drop.click();

    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(
        page
            .getByRole('list', { name: 'Databases' })
            .getByText(SECOND, { exact: true }),
    ).toHaveCount(0);
});
