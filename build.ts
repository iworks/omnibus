/**
 * Bun build pipeline (replaces Gruntfile.js).
 *
 * Usage:
 *   bun run build.ts            # full build: scripts + i18n + release zip
 *   bun run build.ts scripts    # concat + minify JS only
 *   bun run build.ts i18n       # make-pot + make-mo (via wp-cli)
 *   bun run build.ts release    # stage + replace placeholders + zip
 */

import { createWriteStream } from "node:fs";
import fs from "node:fs/promises";
import path from "node:path";

const pkg = JSON.parse(await fs.readFile("package.json", "utf8"));

const buildtime = new Date().toISOString();
const buildyear = new Date().getFullYear();

/** Files that are never copied to the release staging dir. */
const releaseExcludes = [
	/(?:^|\/)\.git(?:\/|$)/,
	/(?:^|\/)\.github(?:\/|$)/,
	/(?:^|\/)\.git(?:hub|lab|ignore|attributes|modules|lab-ci\.yml)(?:\/|$)/,
	/^\.editorconfig$/,
	/(?:^|\/)\.sass-cache(?:\/|$)/,
	/(?:^|\/)node_modules\//,
	/^release\//,
	/^tests?$/,
	/^\.github$/,
	/\.github\//,
	/^package(?:-lock)?\.json$/,
	/^bun\.lock(?:b)?$/,
	/^build\.ts$/,
	/^generate\.ts$/,
	/^Gruntfile\.js$/,
	/^webpack\.config\.js$/,
	/^postcss\.config\.js$/,
	/\.md$/i,
	/^LICENSE$/i,
	/\.map$/,
	/\.pot$|\.po$|\.mo$/,
	/^assets\/sass\//,
	/^assets\/scss\//,
	/\/css\/(?:less|sass|src)\//,
	/\/img\/src\//,
	/\/js\/src\//,
	/\.orig$|\.rej$/,
	/\.log$/,
	/\.tmp$/,
	/\.afpDeleted/,
	/\.DS_Store$/,
];

/** Placeholder replacements for the staged release files (from grunt-replace). */
function replacements(): Array<[RegExp, string]> {
	return [
		[/AUTHOR_NAME/g, pkg.author[0].name],
		[/AUTHOR_URI/g, pkg.author[0].uri],
		[/BUILDTIME/g, buildtime],
		[/IWORKS_OPTIONS_TEXTDOMAIN/g, pkg.name],
		[/IWORKS_RATE_TEXTDOMAIN/g, pkg.name],
		[/PLUGIN_DESCRIPTION/g, pkg.description],
		[/PLUGIN_GITHUB_WEBSITE/g, pkg.repository.website],
		[/PLUGIN_NAME/g, pkg.name],
		[/PLUGIN_REQUIRES_PHP/g, String(pkg.requires.PHP)],
		[/PLUGIN_REQUIRES_WORDPRESS/g, String(pkg.requires.WordPress)],
		[/PLUGIN_TESTED_WORDPRESS/g, String(pkg.tested.WordPress)],
		[/PLUGIN_TAGLINE/g, pkg.tagline],
		[/PLUGIN_TILL_YEAR/g, String(buildyear)],
		[/PLUGIN_TITLE/g, pkg.title],
		[/PLUGIN_URI/g, pkg.homepage],
		[/PLUGIN_VERSION/g, pkg.version],
	];
}

function banner(): string {
	return (
		`/*! ${pkg.title} - v${pkg.version}\n` +
		` * ${pkg.homepage}\n` +
		` * Copyright (c) ${buildyear};` +
		` * Licensed ${pkg.license}` +
		` */\n`
	);
}

/**
 * Concat every assets/scripts/src/admin/*.js into assets/scripts/admin/<name>.js
 * and minify to <name>.min.js with Bun.build (replaces grunt concat + uglify).
 */
async function scripts(): Promise<void> {
	const srcDir = path.join("assets", "scripts", "src", "admin");
	const destDir = path.join("assets", "scripts", "admin");
	await fs.mkdir(destDir, { recursive: true });

	const sources = (await fs.readdir(srcDir)).filter((f) => f.endsWith(".js"));
	for (const file of sources) {
		const source = await fs.readFile(path.join(srcDir, file), "utf8");
		const concatPath = path.join(destDir, file);
		await fs.writeFile(concatPath, banner() + source + "\n");

		const result = await Bun.build({
			entrypoints: [concatPath],
			outdir: destDir,
			naming: { entry: "[dir]/[name].min.[ext]" },
			minify: true,
			banner: banner(),
		});
		if (!result.success) {
			throw new Error(`minify failed for ${file}: ${result.logs.join("\n")}`);
		}
		console.log(`scripts: ${concatPath} + ${concatPath.replace(/\.js$/, ".min.js")}`);
	}
}

/** Generate .pot and compile .po -> .mo via wp-cli (replaces makepot + potomo). */
async function i18n(): Promise<void> {
	const pot = path.join("languages", `${pkg.name}.pot`);
	const exclude = ["node_modules", ".git", ".sass-cache", "release", "tests"];
	const proc = Bun.spawnSync([
		"wp",
		"i18n",
		"make-pot",
		".",
		pot,
		"--slug=" + pkg.name,
		"--domain=" + pkg.name,
		"--exclude=" + exclude.join(","),
	]);
	if (proc.exitCode !== 0) {
		throw new Error("wp i18n make-pot failed:\n" + proc.stderr.toString());
	}
	console.log(`i18n: ${pot}`);

	const poFiles = (await fs.readdir("languages")).filter((f) => f.endsWith(".po"));
	if (poFiles.length > 0) {
		const mo = Bun.spawnSync(["wp", "i18n", "make-mo", "languages"]);
		if (mo.exitCode !== 0) {
			throw new Error("wp i18n make-mo failed:\n" + mo.stderr.toString());
		}
		console.log(`i18n: compiled ${poFiles.length} .po -> .mo`);
	}
}

/** Recursively collect all files below dir (dot files included). */
async function walk(dir: string, root = dir): Promise<string[]> {
	const out: string[] = [];
	for (const entry of await fs.readdir(dir, { withFileTypes: true })) {
		const full = path.join(dir, entry.name);
		if (entry.isDirectory()) {
			out.push(...(await walk(full, root)));
		} else {
			out.push(path.relative(root, full).split(path.sep).join("/"));
		}
	}
	return out;
}

/** Stage release/<version>/<slug>/, run placeholder replacement, verify hygiene. */
async function stage(): Promise<string> {
	const stageDir = path.join("release", pkg.version, pkg.name);
	await fs.rm(path.join("release", pkg.version), { recursive: true, force: true });
	await fs.mkdir(stageDir, { recursive: true });

	const files = (await walk(".")).filter(
		(file) => !releaseExcludes.some((re) => re.test(file)),
	);
	for (const file of files) {
		const dest = path.join(stageDir, file);
		await fs.mkdir(path.dirname(dest), { recursive: true });
		const ext = path.extname(file).toLowerCase();
		if ([".php", ".js", ".css", ".txt", ".json", ".html", ".pot"].includes(ext)) {
			let content = await fs.readFile(file, "utf8");
			for (const [pattern, value] of replacements()) {
				content = content.replace(pattern, value);
			}
			await fs.writeFile(dest, content);
		} else {
			await fs.copyFile(file, dest);
		}
	}

	// Verify: no git artifacts may reach the release (fail the build on a leak).
	const gitArtifacts = files.filter(
		(file) =>
			/(?:^|\/)\.git(?:hub|lab|ignore|attributes|modules|lab-ci\.yml)?(?:\/|$)/.test(file) ||
			/(?:^|\/)\.github(?:\/|$)/.test(file) ||
			/\.orig$|\.rej$/.test(file),
	);
	if (gitArtifacts.length > 0) {
		throw new Error(`git artifacts in release: ${gitArtifacts.join(", ")}`);
	}
	console.log(`stage: ${stageDir} (${files.length} files)`);
	return stageDir;
}

/**
 * Generate an index.php guard in every directory of the staged release
 * (root and all nested dirs). Always generated, never copied, so coverage
 * does not depend on the source tree. Existing guards are left untouched.
 */
async function indexGuard(stageDir: string): Promise<void> {
	const guard = "<?php\n// Silence is golden.\n";
	let created = 0;
	const dirs: string[] = [];
	async function collect(dir: string): Promise<void> {
		dirs.push(dir);
		for (const entry of await fs.readdir(dir, { withFileTypes: true })) {
			if (entry.isDirectory()) await collect(path.join(dir, entry.name));
		}
	}
	await collect(stageDir);
	for (const dir of dirs) {
		const file = path.join(dir, "index.php");
		try {
			if ((await fs.readFile(file, "utf8")) === guard) continue;
		} catch {
			// missing — generate below
		}
		await fs.writeFile(file, guard);
		created++;
	}
	console.log(`indexGuard: ${dirs.length} directories, ${created} guards generated`);
}

/** Zip the staged release with the archiver package (never the zip binary). */
async function compress(stageDir: string): Promise<void> {
	const out = path.join("release", `${pkg.name}.zip`);
	const archiverFactory = (await import("archiver")).default;
	const archive = archiverFactory("zip", { zlib: { level: 9 } });
	await new Promise<void>((resolve, reject) => {
		const output = createWriteStream(out);
		output.on("close", resolve);
		output.on("error", reject);
		archive.on("warning", (err: Error) => {
			if ((err as NodeJS.ErrnoException).code !== "ENOENT") reject(err);
		});
		archive.on("error", reject);
		archive.pipe(output);
		archive.glob(`${pkg.version}/${pkg.name}/**`, {
			cwd: "release",
			ignore: ["**/.DS_Store"],
		});
		void archive.finalize();
	});
	console.log(`compress: ${out}`);
}

function notes(): void {
	console.log("Release notes");
	console.log("  1. Check FORUM for open threads");
	console.log("  2. REPLY to forum threads + unsubscribe");
	console.log("  3. Update the TRANSLATION files");
	console.log("  4. Generate ARCHIVE");
	console.log("  5. Check ARCHIVE structure - it should be a folder with plugin name");
	console.log("  6. INSTALL on a clean WordPress installation");
	console.log("  7. RELEASE the plugin on WordPress.org!");
	console.log("  8. Add git tag!");
	console.log("  9. RELEASE the plugin on GitHub!");
	console.log(" 10. RELEASE the plugin!");
}

const task = process.argv[2] ?? "build";
if (task === "scripts") {
	await scripts();
} else if (task === "i18n") {
	await i18n();
} else if (task === "release") {
	const stageDir = await stage();
	await indexGuard(stageDir);
	await compress(stageDir);
} else if (task === "build") {
	await scripts();
	await i18n();
	const stageDir = await stage();
	await indexGuard(stageDir);
	await compress(stageDir);
	notes();
} else {
	console.error(`Unknown task: ${task}`);
	process.exit(1);
}
