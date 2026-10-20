import { execFile } from 'node:child_process';
import { promisify } from 'node:util';

const run = promisify(execFile);

export default async function prepareHistoryImportReview() {
    if (process.env.LARAVEL_SAIL !== '1') {
        throw new Error('Run historical import browser checks through scripts/merge-sail.sh.');
    }
    const { stdout } = await run('php', ['tests/Browser/support/history-import-review-managers.php']);
    process.stdout.write(stdout);
    await import('./history-import-auth.js');
}
