/**
 * Bun build pipeline (replaces Gruntfile.js).
 *
 * Usage:
 *   bun run build.ts            # full build: scripts + css + i18n + all release flavors
 *   bun run build.ts scripts    # concat + minify JS only
 *   bun run build.ts css        # compile SCSS only
 *   bun run build.ts i18n       # make-pot + make-mo (strict msgfmt, fuzzy excluded)
 *   bun run build.ts release    # stage + replace placeholders + zip (default: wporg)
 *   bun run build.ts release wporg|github|pro
 */

import { createWriteStream } from "node:fs";
import fsSync from "node:fs";
import fs from "node:fs/promises";
import path from "node:path";
import * as sass from "sass";

const pkg = JSON.parse(await fs.readFile("package.json", "utf8"));

const buildtime = new Date().toISOString();
const buildyear = new Date().getFullYear();

/** SCSS files to compile: { css: scss } (mirrors grunt css_files_compile). */
const cssFilesCompile: Record<string, string> = {
	"assets/styles/admin/migrate.css": "assets/sass/admin/migrate.scss",
};

/** Release flavors. */
type Flavor = "wporg" | "github" | "pro";

const flavors: Flavor[] = ["wporg", "github", "pro"];

/**
 * Files that are never copied to the release staging dir.
 * Per-flavor extras are added by releaseExcludes().
 */
const baseReleaseExcludes = [
	/(?:^|\/)\.git(?:\/|$)/,
	/(?:^|\/)\.github(?:\/|$)/,
	/(?:^|\/)\.git(?:hub|lab|ignore|attributes|modules|lab-ci\.yml)(?:\/|$)/,
	/^includes\/iworks\/omnibus\/multi-currency\/bitbucket-pipelines\.yml$/,
	/^\.editorconfig$/,
	/(?:^|\/)\.sass-cache(?:\/|$)/,
	/(?:^|\/)node_modules\//,
	/^release\//,
	/^tests?\//,
	/^\.playwright-mcp\//,
	/^package(?:-lock)?\.json$/,
	/^bun\.lock(?:b)?$/,
	/^build\.ts$/,
	/^generate\.ts$/,
	/^test-migration\.ts$/,
	/^update-libs\.ts$/,
	/^vendor\//,
	/^composer\.(json|lock)$/,
	/^phpunit\.xml\.dist$/,
	/^\.phpunit\.cache\//,
	/^\.phpunit\.result\.cache$/,
	/^coverage\//,
	/^wp-admin\//,
	/^Gruntfile\.js$/,
	/^webpack\.config\.js$/,
	/^postcss\.config\.js$/,
	/\.md$/i,
	/^LICENSE$/i,
	/\.map$/,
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

/**
 * Per-flavor exclusion extras:
 * - wporg: the multi-currency submodule is dev-only, not shipped, and
 *   the IWORKS_OMNIBUS_IS_PRO constant is not defined (free features).
 *   .po/.mo translation files are not shipped either (WordPress.org
 *   serves translations from translate.wordpress.org).
 * - github: multi-currency excluded, languages (.po/.mo) shipped.
 * - pro: includes multi-currency, ships languages (.po/.mo), but excludes
 *   the iworks/rate submodule (omnibus.php guards its include with
 *   file_exists(), so the zip works without it).
 * - The .pot template ships in every flavor.
 */
function releaseExcludes(flavor: Flavor): RegExp[] {
	const excludes = [...baseReleaseExcludes];
	if (flavor === "wporg" || flavor === "github") {
		excludes.push(/^includes\/iworks\/omnibus\/multi-currency\//);
	}
	if (flavor === "wporg") {
		excludes.push(/\.po$|\.mo$/);
	} else if (flavor === "pro") {
		excludes.push(/^includes\/iworks\/rate\//);
	}
	return excludes;
}

/** Placeholder replacements for the staged release files (from grunt-replace). */
function replacements(flavor: Flavor): Array<[RegExp, string]> {
	const rows: Array<[RegExp, string]> = [
		[/AUTHOR_NAME/g, pkg.author[0].name],
		[/AUTHOR_URI/g, pkg.author[0].uri],
		[/PLUGIN_BUILDTIME/g, buildtime],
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
		// Dev license server URL is replaced with the production server in every release.
		[/https:\/\/wordpress\.test\//g, "https://premium.iworks.pl/"],
		// The license gate client is a shared library: its translation
		// domain is switched to the host plugin domain in every release.
		[/,\s'iworks-license-gate-client'\s\)/g, ", 'omnibus' )"],
	];
	/**
	 * Pro features are gated by the IWORKS_OMNIBUS_IS_PRO constant.
	 * The license gate client ships in every flavor, so the constant
	 * (not the file presence) is the Pro marker in releases. The pro
	 * flavor defines it as true, the free flavors as false.
	 */
	const marker = /^\/\/ IS_PRO_BUILD\n/m;
	if (flavor === "pro") {
		rows.push([marker, "define( 'IWORKS_OMNIBUS_IS_PRO', true );\n"]);
	} else {
		rows.push([marker, "define( 'IWORKS_OMNIBUS_IS_PRO', false );\n"]);
	}
	return rows;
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

/** Compile SCSS to CSS (replaces grunt sass; grunt cssmin target list is empty). */
async function css(): Promise<void> {
	for (const [cssOut, scssIn] of Object.entries(cssFilesCompile)) {
		const result = sass.compile(scssIn, { style: "expanded" });
		await fs.mkdir(path.dirname(cssOut), { recursive: true });
		await fs.writeFile(cssOut, banner() + result.css + "\n");
		console.log(`css: ${scssIn} -> ${cssOut}`);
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
		// Compile with strict msgfmt so `#, fuzzy` (unreviewed, often
		// machine-translated) entries stay out of the shipped .mo.
		// wp i18n make-mo does not skip fuzzy entries.
		let compiled = 0;
		for (const po of poFiles) {
			const mo = `languages/${po.replace(/\.po$/, ".mo")}`;
			const proc = Bun.spawnSync(["msgfmt", "-o", mo, `languages/${po}`]);
			if (proc.exitCode !== 0) {
				throw new Error(`msgfmt failed for ${po}:\n` + proc.stderr.toString());
			}
			compiled++;
		}
		console.log(`i18n: compiled ${compiled} .po -> .mo (fuzzy entries excluded)`);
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

/** Stage release/<flavor>/<slug>/, run placeholder replacement, verify hygiene. */
async function stage(flavor: Flavor): Promise<string> {
	const flavorDir = path.join("release", flavor);
	const stageDir = path.join(flavorDir, pkg.name);
	await fs.rm(flavorDir, { recursive: true, force: true });
	await fs.mkdir(stageDir, { recursive: true });

	const excludes = releaseExcludes(flavor);
	const files = (await walk(".")).filter(
		(file) => !excludes.some((re) => re.test(file)),
	);
	for (const file of files) {
		const dest = path.join(stageDir, file);
		await fs.mkdir(path.dirname(dest), { recursive: true });
		const ext = path.extname(file).toLowerCase();
		if ([".php", ".js", ".css", ".txt", ".json", ".html", ".pot"].includes(ext)) {
			let content = await fs.readFile(file, "utf8");
			for (const [pattern, value] of replacements(flavor)) {
				content = content.replace(pattern, value);
			}
			await fs.writeFile(dest, content);
		} else {
			await fs.copyFile(file, dest);
		}
	}

	// Verify: no excluded files may reach the release (fail the build on a leak).
	const leaked = (await walk(stageDir, stageDir)).filter((file) =>
		excludes.some((re) => re.test(file)),
	);
	if (leaked.length > 0) {
		throw new Error(`forbidden files in release: ${leaked.join(", ")}`);
	}
	// Verify: the shared license gate client library must ship with the
	// host plugin text domain, never its own library domain.
	const wrongDomain: string[] = [];
	for (const file of await walk(stageDir, stageDir)) {
		if (!/\.(php|js)$/.test(file)) {
			continue;
		}
		const content = await fs.readFile(path.join(stageDir, file), "utf8");
		if (/,\s*'iworks-license-gate-client'\s*\)/.test(content)) {
			wrongDomain.push(file);
		}
	}
	if (wrongDomain.length > 0) {
		throw new Error(
			`translation domain not rewritten to "${pkg.name}" in: ${wrongDomain.join(", ")}`,
		);
	}
	console.log(`stage: ${stageDir} (${files.length} files)`);
	return stageDir;
}

const GUARD = `<?php\n// Silence is golden.\n`;

/** Recursively collect every directory under dir (including dir itself). */
function listDirs(dir: string): string[] {
	const out: string[] = [dir];
	for (const entry of fsSync.readdirSync(dir, { withFileTypes: true })) {
		if (entry.isDirectory()) {
			out.push(...listDirs(path.join(dir, entry.name)));
		}
	}
	return out;
}

/**
 * Ensure every directory in the release has an index.php guard
 * (generated, not copied — see wp-index-guards skill).
 */
async function indexGuard(stageDir: string): Promise<void> {
	let n = 0;
	for (const dir of listDirs(stageDir)) {
		const guard = path.join(dir, "index.php");
		if (!fsSync.existsSync(guard)) {
			await fs.writeFile(guard, GUARD);
			n++;
		}
	}
	// Verify: zero directories may lack a guard.
	const missing = listDirs(stageDir).filter(
		(dir) => !fsSync.existsSync(path.join(dir, "index.php")),
	);
	if (missing.length > 0) {
		throw new Error(`directories missing index.php guard: ${missing.join(", ")}`);
	}
	console.log(`indexGuard: ${n} files generated`);
}

/** Stage + generate index.php guards (runs after staging, before zip). */
async function stageWithGuards(flavor: Flavor): Promise<string> {
	const stageDir = await stage(flavor);
	await indexGuard(stageDir);
	return stageDir;
}

/** Zip the staged release with the archiver package (never the zip binary). */
async function compress(stageDir: string, flavor: Flavor): Promise<void> {
	// WordPress.org downloads convention: <slug>.<version>.zip
	const out = path.join("release", flavor, `${pkg.name}.${pkg.version}.zip`);
	const { ZipArchive } = await import("archiver");
	const archive = new ZipArchive({ zlib: { level: 9 } });
	await new Promise<void>((resolve, reject) => {
		const output = createWriteStream(out);
		output.on("close", resolve);
		output.on("error", reject);
		archive.on("warning", (err: Error) => {
			if ((err as NodeJS.ErrnoException).code !== "ENOENT") reject(err);
		});
		archive.on("error", reject);
		archive.pipe(output);
		archive.glob(`${pkg.name}/**`, {
			cwd: path.join("release", flavor),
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

/**
 * Pro flavor sanity check: the multi-currency module is the core of
 * the Pro build. If the directory is missing, empty, or has no
 * class-iworks-omnibus-multi-currency* file, the pro release cannot
 * work - skip it entirely instead of shipping a broken zip.
 */
async function proModuleCheck(): Promise<boolean> {
	const dir = path.join("includes", "iworks", "omnibus", "multi-currency");
	try {
		const entries = await fs.readdir(dir);
		const classes = entries.filter((name) =>
			name.startsWith("class-iworks-omnibus-multi-currency"),
		);
		if (entries.length === 0 || classes.length === 0) {
			console.error(
				`pro check: ${dir} has no class-iworks-omnibus-multi-currency* file - skipping the pro flavor`,
			);
			return false;
		}
	} catch {
		console.error(
			`pro check: directory ${dir} is missing - skipping the pro flavor`,
		);
		return false;
	}
	return true;
}

const task = process.argv[2] ?? "build";
if (task === "scripts") {
	await scripts();
} else if (task === "css") {
	await css();
} else if (task === "i18n") {
	await i18n();
} else if (task === "release") {
	const flavorArg = process.argv[3] ?? "wporg";
	if (!flavors.includes(flavorArg as Flavor)) {
		console.error(`Unknown flavor: ${flavorArg} (expected: ${flavors.join(", ")})`);
		process.exit(1);
	}
	const flavor = flavorArg as Flavor;
	if (flavor === "pro" && !(await proModuleCheck())) {
		process.exit(1);
	}
	await compress(await stageWithGuards(flavor), flavor);
} else if (task === "build") {
	await scripts();
	await css();
	await i18n();
	for (const flavor of flavors) {
		if (flavor === "pro" && !(await proModuleCheck())) {
			continue;
		}
		await compress(await stageWithGuards(flavor), flavor);
	}
	notes();
} else {
	console.error(`Unknown task: ${task}`);
	process.exit(1);
}
