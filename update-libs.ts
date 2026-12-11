/**
 * Update iWorks vendor libraries (git submodules).
 *
 * Usage: bun run update-libs [name ...]
 *        bun run update-libs              # update all
 *        bun run update-libs rate         # update iworks/rate only
 *
 * Libraries not present in this project are skipped.
 */

import fs from "node:fs/promises";

const LIBS = [
	{ name: "rate", path: "includes/iworks/rate" },
	{ name: "options", path: "includes/iworks/options" },
];

function git(args: string[], cwd?: string): string {
	const proc = Bun.spawnSync(["git", ...args], {
		cwd,
		stdout: "pipe",
		stderr: "pipe",
	});
	if (proc.exitCode !== 0) {
		throw new Error(
			`git ${args.join(" ")} failed:\n${proc.stderr.toString()}`,
		);
	}
	return proc.stdout.toString().trim();
}

async function main() {
	const wanted = process.argv.slice(2);
	const libs = wanted.length > 0 ? LIBS.filter((l) => wanted.includes(l.name)) : LIBS;
	const missing = wanted.filter((w) => !LIBS.some((l) => l.name === w));
	if (missing.length > 0) {
		console.error(`Unknown library: ${missing.join(", ")}`);
		process.exit(1);
	}

	let updated = 0;
	for (const lib of libs) {
		try {
			await fs.access(lib.path);
		} catch {
			console.log(`skip: ${lib.name} (${lib.path}) not present in this project`);
			continue;
		}
		const before = git(["rev-parse", "HEAD"], lib.path);
		git(["submodule", "update", "--remote", "--recursive", lib.path]);
		const after = git(["rev-parse", "HEAD"], lib.path);
		const describe = git(["describe", "--tags", "--always"], lib.path);
		if (before === after) {
			console.log(`ok: ${lib.path} already at ${describe} (${after.slice(0, 8)})`);
		} else {
			console.log(
				`updated: ${lib.path} ${before.slice(0, 8)} -> ${describe} (${after.slice(0, 8)})`,
			);
			updated++;
		}
	}
	console.log(updated > 0 ? `\n${updated} library(ies) updated - remember to commit.` : "\nnothing to update.");
}

await main();
