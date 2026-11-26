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
const DB = 'dbzuper_e2e_tbl';
const NAME = 'Table actions MySQL server';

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

const cleanup = () => mysql(`DROP DATABASE IF EXISTS ${DB}`);

let context: BrowserContext;
let page: Page;
let workspace = '';

const sidebar = () => page.getByRole('tree', { name: 'Tables' });
const row = (name: string) =>
    sidebar().getByRole('treeitem', { name: new RegExp(`^${name}(,|$)`) });

async function openMenu(name: string, item: string) {
    await row(name).click({ button: 'right' });
    await page.getByRole('menuitem', { name: item }).click();
}

test.beforeAll(async ({ browser }) => {
    test.skip(!available(), 'MySQL test server is not running');
    cleanup();
    mysql(
        [
            `CREATE DATABASE ${DB}`,
            `CREATE TABLE ${DB}.items (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(40) NOT NULL)`,
            `INSERT INTO ${DB}.items (label) VALUES ('one'), ('two'), ('three')`,
        ].join(';;'),
    );
    ({ context, page } = await newSignedInContext(browser));
});

test.afterAll(async () => {
    await context?.close();
    if (available()) cleanup();
});

test('opens the workspace of a database with an items table', async () => {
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
    const connectionPath = (await link.getAttribute('href')) ?? '';
    expect(connectionPath).toMatch(/^\/c\/\d+$/);
    workspace = `${connectionPath}/${DB}`;

    await page.goto(workspace);
    await expect(row('items')).toBeVisible();
    await row('items').click();
    await expect(page.getByRole('tab', { name: /items/ })).toBeVisible();
});

test('duplicates the table', async () => {
    await openMenu('items', 'Duplicate…');
    const dialog = page.getByRole('dialog', { name: 'Duplicate items' });
    await expect(dialog.getByLabel('New name')).toHaveValue('items_copy');
    const confirm = dialog.getByRole('button', {
        name: 'Duplicate',
        exact: true,
    });
    await expect(confirm).toBeEnabled();
    await confirm.click();

    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(row('items_copy')).toBeVisible();
});

test('renames the copy and its open tab follows', async () => {
    await row('items_copy').click();
    await expect(page.getByRole('tab', { name: /items_copy/ })).toBeVisible();

    await openMenu('items_copy', 'Rename…');
    const dialog = page.getByRole('dialog', { name: 'Rename items_copy' });
    await dialog.getByLabel('New name').fill('items_two');
    const confirm = dialog.getByRole('button', {
        name: 'Rename',
        exact: true,
    });
    await expect(confirm).toBeEnabled();
    await confirm.click();

    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(row('items_two')).toBeVisible();
    await expect(row('items_copy')).toHaveCount(0);
    await expect(page.getByRole('tab', { name: /items_two/ })).toBeVisible();
    await expect(page.getByRole('tab', { name: /items_copy/ })).toHaveCount(0);
});

test('sets the table comment from Properties', async () => {
    await openMenu('items_two', 'Properties…');
    const dialog = page.getByRole('dialog', {
        name: 'Properties of items_two',
    });
    await dialog.getByLabel('Comment').fill('hello');
    const apply = dialog.getByRole('button', { name: 'Apply' });
    await expect(apply).toBeEnabled();
    await apply.click();
    await expect(page.getByRole('dialog')).toHaveCount(0);

    await openMenu('items_two', 'Properties…');
    await expect(
        page
            .getByRole('dialog', { name: 'Properties of items_two' })
            .getByLabel('Comment'),
    ).toHaveValue('hello');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('empties the table after typing its name', async () => {
    await openMenu('items_two', 'Empty…');
    const dialog = page.getByRole('dialog', { name: 'Empty items_two' });
    const empty = dialog.getByRole('button', { name: 'Empty table' });
    await expect(empty).toBeDisabled();
    await dialog.getByLabel(/Type .* to confirm/).fill('items_two');
    await expect(empty).toBeEnabled();
    await empty.click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('drops the table after typing its name', async () => {
    await openMenu('items_two', 'Drop…');
    const dialog = page.getByRole('dialog', { name: 'Drop items_two' });
    const drop = dialog.getByRole('button', { name: 'Drop table' });
    await expect(drop).toBeDisabled();
    await dialog.getByLabel(/Type .* to confirm/).fill('items_two');
    await expect(drop).toBeEnabled();
    await drop.click();

    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(row('items_two')).toHaveCount(0);
    await expect(page.getByRole('tab', { name: /items_two/ })).toHaveCount(0);
    await expect(row('items')).toBeVisible();
});
