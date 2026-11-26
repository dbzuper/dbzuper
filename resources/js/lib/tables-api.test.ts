import { afterEach, describe, expect, it, vi } from 'vitest';
import { tableAdminActions, tablesApi } from './tables-api';

afterEach(() => vi.unstubAllGlobals());

describe('tableAdminActions', () => {
    it('follows the driver and kind', () => {
        expect(tableAdminActions('mysql', 'table')).toHaveLength(5);
        expect(tableAdminActions('pgsql', 'table')).toContain('properties');
        expect(tableAdminActions('mariadb', 'view')).toEqual([
            'rename',
            'drop',
        ]);
        expect(tableAdminActions('sqlite', 'table')).toEqual([
            'rename',
            'duplicate',
            'empty',
            'drop',
        ]);
        expect(tableAdminActions('sqlite', 'view')).toEqual(['drop']);
    });
});

describe('tablesApi', () => {
    it('posts real JSON booleans and encodes the table in the options URL', async () => {
        const fetchMock = vi.fn().mockImplementation(() =>
            Promise.resolve(
                new Response(JSON.stringify({ ok: true, table: 'x' }), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            ),
        );
        vi.stubGlobal('fetch', fetchMock);
        await tablesApi.duplicate('7:shop', {
            table: 'a/b',
            new_name: 'c',
            rows: false,
        });
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/api/c/7:shop/table-actions/duplicate');
        expect(JSON.parse(init.body)).toEqual({
            table: 'a/b',
            new_name: 'c',
            rows: false,
        });
        await tablesApi.options('7', 'a b/é');
        expect(fetchMock.mock.calls[1][0]).toBe(
            '/api/c/7/tables/a%20b%2F%C3%A9/admin',
        );
    });
});
