<?php

/*
 * Standalone tests of the GitHub repository source rules - no Pelican, Laravel or Composer needed:
 *
 *     php minecraft-modrinth/tests/GitHubSourceRulesTest.php
 *
 * Not part of the distributed plugin (dist/minecraft-modrinth.zip leaves tests/ out).
 */

declare(strict_types=1);

require __DIR__.'/../src/GitHub/CiStatus.php';
require __DIR__.'/../src/GitHub/GitHubSourceException.php';
require __DIR__.'/../src/GitHub/GitHubSourceRules.php';
require __DIR__.'/../src/Modrinth/ModrinthRules.php';

use Boy132\MinecraftModrinth\GitHub\CiStatus;
use Boy132\MinecraftModrinth\GitHub\GitHubSourceException;
use Boy132\MinecraftModrinth\GitHub\GitHubSourceRules as R;
use Boy132\MinecraftModrinth\Modrinth\ModrinthRules as M;

final class Result
{
    public static int $checks = 0;

    public static int $failures = 0;
}

function check(bool $condition, string $name): void
{
    Result::$checks++;
    if (!$condition) {
        Result::$failures++;
        echo "FAIL: $name\n";
    }
}

function throwsReason(callable $fn, string $reason): bool
{
    try {
        $fn();
    } catch (GitHubSourceException $exception) {
        return $exception->reason === $reason;
    }

    return false;
}

$sha = str_repeat('a', 40);
$jarSha = hash('sha256', 'jar');

$entry = fn (array $overrides = []) => array_merge([
    'id' => 'gdprerase-paper',
    'name' => 'GdprErase',
    'platform' => 'paper',
    'version' => '1.4.0',
    'path' => 'minecraft/GdprErase/paper/releases/gdprerase-paper-1.4.0.jar',
    'sha256' => $jarSha,
    'size' => 3,
    'frozen' => false,
], $overrides);

$index = fn (array $plugins, mixed $schema = 1) => json_encode(['schema' => $schema, 'plugins' => $plugins]);

// Repository / branch / index path settings
check(R::isValidRepository('Martindob/Ethoria.cz'), 'repository ok');
check(R::isValidRepository('a-b/c_d.e-f'), 'repository with allowed characters');
check(!R::isValidRepository('owner/..'), 'repository ..');
check(!R::isValidRepository('owner/.'), 'repository .');
check(!R::isValidRepository('owner'), 'repository without name');
check(!R::isValidRepository('owner/repo/extra'), 'repository with extra segment');
check(!R::isValidRepository('own_er/repo'), 'owner with underscore');
check(!R::isValidRepository(str_repeat('a', 40).'/repo'), 'owner too long');
check(!R::isValidRepository('owner/re po'), 'repository with space');
check(!R::isValidRepository('https://github.com/owner/repo'), 'repository URL');

check(R::isValidBranch('main'), 'branch main');
check(R::isValidBranch('release/1.x'), 'branch with slash');
check(!R::isValidBranch('../main'), 'branch ..');
check(!R::isValidBranch('/main'), 'branch leading slash');
check(!R::isValidBranch('main/'), 'branch trailing slash');
check(!R::isValidBranch('a//b'), 'branch double slash');
check(!R::isValidBranch('-x'), 'branch leading dash');
check(!R::isValidBranch('x.lock'), 'branch .lock');
check(!R::isValidBranch('a/.hidden'), 'branch hidden segment');
check(!R::isValidBranch('main?x=1'), 'branch with query');
check(!R::isValidBranch(''), 'empty branch');

check(R::isValidIndexPath('minecraft/releases.json'), 'index path default');
check(!R::isValidIndexPath('/minecraft/releases.json'), 'index path absolute');
check(!R::isValidIndexPath('minecraft/../releases.json'), 'index path ..');
check(!R::isValidIndexPath('minecraft/./releases.json'), 'index path .');
check(!R::isValidIndexPath('minecraft//releases.json'), 'index path //');
check(!R::isValidIndexPath('minecraft\\releases.json'), 'index path backslash');
check(!R::isValidIndexPath('minecraft/releases.yml'), 'index path not json');
check(!R::isValidIndexPath('minecraft/releases.json?ref=x'), 'index path with query');

check(R::isPlausibleToken('github_pat_11ABCDEFG0123456789_abcdefghijklmnopqrstuvwxyz'), 'fine-grained token');
check(R::isPlausibleToken('ghp_'.str_repeat('a', 36)), 'classic token');
check(!R::isPlausibleToken('short'), 'short token');
check(!R::isPlausibleToken("ghp_abc\nX-Other: 1".str_repeat('a', 20)), 'token with newline');

// Index validation
$parsed = R::parseIndex($index([$entry()]));
check(count($parsed['plugins']) === 1 && $parsed['problems'] === [], 'valid index');
check($parsed['plugins'][0]['filename'] === 'gdprerase-paper-1.4.0.jar', 'filename is basename of path');

check(throwsReason(fn () => R::parseIndex($index([$entry()], 2)), GitHubSourceException::UNSUPPORTED_SCHEMA), 'unknown schema');
check(throwsReason(fn () => R::parseIndex($index([$entry()], '1')), GitHubSourceException::UNSUPPORTED_SCHEMA), 'schema as string');
check(throwsReason(fn () => R::parseIndex(json_encode(['plugins' => []])), GitHubSourceException::UNSUPPORTED_SCHEMA), 'missing schema');
check(throwsReason(fn () => R::parseIndex('{not json'), GitHubSourceException::INVALID_INDEX), 'invalid json');
check(throwsReason(fn () => R::parseIndex(json_encode(['schema' => 1])), GitHubSourceException::INVALID_INDEX), 'missing plugins');
check(throwsReason(fn () => R::parseIndex(json_encode(['schema' => 1, 'plugins' => ['a' => $entry()]])), GitHubSourceException::INVALID_INDEX), 'plugins not a list');
check(throwsReason(fn () => R::parseIndex(str_repeat(' ', R::MAX_INDEX_BYTES + 1)), GitHubSourceException::INVALID_INDEX), 'index too large');

$invalid = [
    'path traversal' => ['path' => 'minecraft/../../etc/passwd.jar'],
    'absolute path' => ['path' => '/minecraft/x.jar'],
    'not a jar' => ['path' => 'minecraft/x.zip'],
    'hidden jar' => ['path' => 'minecraft/.x.jar'],
    'path with backslash' => ['path' => 'minecraft\\x.jar'],
    'bad version' => ['version' => '1.4'],
    'version with suffix' => ['version' => '1.4.0-SNAPSHOT'],
    'version leading zero' => ['version' => '01.4.0'],
    'bad sha' => ['sha256' => 'xyz'],
    'short sha' => ['sha256' => str_repeat('a', 63)],
    'bad platform' => ['platform' => 'fabric'],
    'size zero' => ['size' => 0],
    'size string' => ['size' => '3'],
    'size too big' => ['size' => R::MAX_JAR_BYTES + 1],
    'bad id' => ['id' => '../x'],
    'bad name' => ['name' => '<script>'],
];
foreach ($invalid as $name => $override) {
    $result = R::parseIndex($index([$entry($override)]));
    check($result['plugins'] === [] && count($result['problems']) === 1, "invalid entry skipped: $name");
}

$result = R::parseIndex($index([$entry(), $entry(['name' => 'Other'])]));
check(count($result['plugins']) === 1 && count($result['problems']) === 1, 'duplicate id skipped');

$result = R::parseIndex($index([$entry(), $entry(['id' => 'other', 'path' => 'x/gdprerase-paper-1.4.0.jar'])]));
check(count($result['plugins']) === 1 && count($result['problems']) === 1, 'duplicate file name on the same platform skipped');

$result = R::parseIndex($index([$entry(), $entry(['id' => 'gdprerase-velocity', 'platform' => 'velocity', 'path' => 'x/gdprerase-paper-1.4.0.jar'])]));
check(count($result['plugins']) === 2, 'same file name on different platforms allowed');

$result = R::parseIndex($index([$entry(['sha256' => strtoupper($jarSha), 'frozen' => true])]));
check($result['plugins'][0]['sha256'] === $jarSha && $result['plugins'][0]['frozen'] === true, 'sha256 lower-cased, frozen kept');

$result = R::parseIndex($index([$entry(['frozen' => 'yes'])]));
check($result['plugins'][0]['frozen'] === false, 'frozen only true when boolean true');

// CI evaluation
$run = fn (string $status, ?string $conclusion, array $overrides = []) => array_merge(['head_sha' => $sha, 'event' => 'push', 'status' => $status, 'conclusion' => $conclusion], $overrides);

check(R::evaluateWorkflowRuns([], $sha) === CiStatus::Unverified, 'no runs = unverified');
check(R::evaluateWorkflowRuns([$run('completed', 'success')], $sha) === CiStatus::Green, 'one success = green');
check(R::evaluateWorkflowRuns([$run('completed', 'success'), $run('completed', 'skipped'), $run('completed', 'neutral')], $sha) === CiStatus::Green, 'success + skipped + neutral = green');
check(R::evaluateWorkflowRuns([$run('completed', 'skipped')], $sha) === CiStatus::Unverified, 'only skipped = unverified');
check(R::evaluateWorkflowRuns([$run('completed', 'success'), $run('in_progress', null)], $sha) === CiStatus::Pending, 'running = pending');
check(R::evaluateWorkflowRuns([$run('completed', 'success'), $run('queued', null)], $sha) === CiStatus::Pending, 'queued = pending');
check(R::evaluateWorkflowRuns([$run('completed', 'failure'), $run('in_progress', null)], $sha) === CiStatus::Failed, 'failure beats pending');
foreach (['failure', 'cancelled', 'timed_out', 'action_required', 'startup_failure', 'stale', null] as $conclusion) {
    check(R::evaluateWorkflowRuns([$run('completed', 'success'), $run('completed', $conclusion)], $sha) === CiStatus::Failed, 'conclusion '.var_export($conclusion, true).' = failed');
}
check(R::evaluateWorkflowRuns([$run('completed', 'success', ['head_sha' => str_repeat('b', 40)])], $sha) === CiStatus::Unverified, 'runs of other commits ignored');
check(R::evaluateWorkflowRuns([$run('completed', 'success', ['event' => 'pull_request', 'head_branch' => 'claude/x'])], $sha, 'main') === CiStatus::Green, 'pull request CI of the same commit counts (fast-forward merge)');
check(R::evaluateWorkflowRuns([$run('completed', 'failure', ['event' => 'pull_request', 'head_branch' => 'claude/x'])], $sha, 'main') === CiStatus::Failed, 'failed pull request CI of the same commit = failed');
check(R::evaluateWorkflowRuns([$run('completed', 'success', ['event' => 'workflow_dispatch', 'head_branch' => 'main'])], $sha, 'main') === CiStatus::Green, 'manual run on the branch counts');
check(R::evaluateWorkflowRuns([$run('completed', 'success', ['event' => 'workflow_dispatch', 'head_branch' => 'dev'])], $sha, 'main') === CiStatus::Unverified, 'manual run on another branch ignored');
check(R::evaluateWorkflowRuns([$run('completed', 'success', ['event' => 'push', 'head_branch' => 'dev'])], $sha, 'main') === CiStatus::Unverified, 'push to another branch ignored');
check(R::evaluateWorkflowRuns([
    $run('completed', 'cancelled', ['event' => 'pull_request', 'workflow_id' => 7, 'run_number' => 10]),
    $run('completed', 'success', ['event' => 'pull_request', 'workflow_id' => 7, 'run_number' => 11]),
], $sha, 'main') === CiStatus::Green, 'cancelled run replaced by a newer run of the same workflow');
check(R::evaluateWorkflowRuns([
    $run('completed', 'failure', ['workflow_id' => 7, 'run_number' => 10, 'run_attempt' => 1]),
    $run('completed', 'success', ['workflow_id' => 7, 'run_number' => 10, 'run_attempt' => 2]),
], $sha) === CiStatus::Green, 'successful re-run replaces the failed attempt');
check(R::evaluateWorkflowRuns([
    $run('completed', 'success', ['workflow_id' => 7, 'run_number' => 11]),
    $run('completed', 'failure', ['workflow_id' => 8, 'run_number' => 3]),
], $sha) === CiStatus::Failed, 'failure of another workflow still fails');
check(R::evaluateWorkflowRuns([$run('completed', 'failure', ['event' => 'schedule']), $run('completed', 'success')], $sha) === CiStatus::Green, 'failed non-push run ignored');

// Versions
check(R::compareVersions('1.10.0', '1.9.9') > 0, '1.10.0 > 1.9.9');
check(R::compareVersions('2.0.0', '10.0.0') < 0, '2.0.0 < 10.0.0');
check(R::compareVersions('1.4.0', '1.4.0') === 0, 'equal versions');
check(R::isNewerVersion('1.4.1', '1.4.0'), 'newer patch');
check(!R::isNewerVersion('1.4.0', '1.4.0'), 'same version not newer');
check(!R::isNewerVersion('1.3.9', '1.4.0'), 'older not newer');
check(!R::isNewerVersion('1.5.0', 'garbage'), 'unparsable installed version is never auto-replaced');

// File names
check(R::jarStem('gdprerase-paper-1.4.0.jar') === 'gdprerase-paper', 'stem strips version');
check(R::jarStem('GdprErase-Paper-2.0.jar') === 'gdprerase-paper', 'stem lower-cases');
check(R::jarStem('EthoriaLeaderboard-1.0.0-SNAPSHOT.jar') === 'ethorialeaderboard', 'stem strips suffix');
check(R::jarStem('plugin.jar') === 'plugin', 'stem without version');
check(R::jarStem(R::alternativeFilename('gdprerase-paper-1.4.0.jar', $jarSha)) === 'gdprerase-paper', 'alternative name has the same stem');
// 1.9.2: a jar without a version in its name, with the hash suffix of alternativeFilename()
foreach (['a1b2c3d4e5f6', '3f9c2b7a1d00', '123456789012', 'abcdefabcdef', '1e5000000000'] as $hash) {
    check(R::jarStem("EthoriaRename-$hash.jar") === 'ethoriarename', "stem without the hash $hash");
    check(R::looksLikeSamePlugin("EthoriaRename-$hash.jar", 'EthoriaRename.jar', 'EthoriaRename'), "hash suffix $hash = same plugin");
    check(!R::isNewerThanRepository("EthoriaRename-$hash.jar", ['version' => '1.6.3']), "hash $hash is not a version");
}
check(R::jarStem('EthoriaRename-abcdef.jar') === 'ethoriarename-abcdef', 'another suffix is not a hash');
check(R::jarStem('EthoriaRename-addon-a1b2c3d4e5f6.jar') === 'ethoriarename-addon', 'hash suffix of another plugin');
check(R::jarStem('a1b2c3d4e5f6.jar') === 'a1b2c3d4e5f6', 'a name that is only a hash stays');
check(R::newerDeclaredVersion(['1.6.4'], ['version' => '1.6.3']) === '1.6.4', 'newer declared version');
check(R::newerDeclaredVersion(['1.6.4-SNAPSHOT'], ['version' => '1.6.3']) === '1.6.4-SNAPSHOT', 'newer declared snapshot');
check(R::newerDeclaredVersion(['1.6.3', '1.6.2', '${project.version}', ''], ['version' => '1.6.3']) === null, 'same, older or no usable declared version');
check(R::belongsToSamePlugin('gdprerase-paper-1.3.0.jar', 'gdprerase-paper-1.4.0.jar'), 'other version = same plugin');
check(!R::belongsToSamePlugin('gdprerase-velocity-1.4.0.jar', 'gdprerase-paper-1.4.0.jar'), 'other platform = different plugin');
check(!R::belongsToSamePlugin('gdprerase-paper-addon-1.0.0.jar', 'gdprerase-paper-1.4.0.jar'), 'addon = different plugin');
check(!R::belongsToSamePlugin('gdprerase-paper-1.3.0.jar.part', 'gdprerase-paper-1.4.0.jar'), 'non-jar ignored');
check(R::looksLikeSamePlugin('GdprErase.jar', 'gdprerase-paper-1.4.0.jar', 'GdprErase'), 'manual jar named after the plugin');
check(R::looksLikeSamePlugin('GdprErase-1.3.jar', 'gdprerase-paper-1.4.0.jar', 'GdprErase'), 'manual versioned jar named after the plugin');
check(R::looksLikeSamePlugin('gdprerase-paper-1.3.0.jar', 'gdprerase-paper-1.4.0.jar', 'GdprErase'), 'other version of the file');
check(!R::looksLikeSamePlugin('Vault-1.7.3.jar', 'gdprerase-paper-1.4.0.jar', 'GdprErase'), 'unrelated jar');
check(!R::looksLikeSamePlugin('GdprErase', 'gdprerase-paper-1.4.0.jar', 'GdprErase'), 'folder of the plugin is not a jar');
check(R::alternativeFilename('a-1.0.0.jar', $jarSha) === 'a-1.0.0-'.substr($jarSha, 0, 12).'.jar', 'alternative file name');
check(R::isValidJarFilename('gdprerase-paper-1.4.0.jar'), 'valid jar name');
check(!R::isValidJarFilename('.hidden.jar'), 'hidden jar name');
check(!R::isValidJarFilename('a/b.jar'), 'jar name with slash');
check(!R::isValidJarFilename('a..b.jar'), 'jar name with ..');
check(!R::isValidJarFilename('config.yml'), 'not a jar');

// Platform mapping
check(R::platformForLoaderTags(['minecraft', 'paper']) === 'paper', 'paper tag');
check(R::platformForLoaderTags(['minecraft', 'purpur']) === 'paper', 'purpur runs paper plugins');
check(R::platformForLoaderTags(['minecraft', 'velocity', 'proxy']) === 'velocity', 'velocity tag');
check(R::platformForLoaderTags(['minecraft', 'fabric']) === null, 'fabric has no platform');
check(R::platformForLoaderTags(['minecraft', 'folia']) === null, 'folia is not assumed to run paper plugins');

// Checksum / size
check(R::verifyJar('jar', 3, $jarSha), 'matching jar');
check(R::verifyJar('jar', 3, strtoupper($jarSha)), 'upper-case sha accepted');
check(!R::verifyJar('jar', 4, $jarSha), 'size mismatch');
check(!R::verifyJar('jaR', 3, $jarSha), 'hash mismatch');

// Rate limits and redirects
check(R::retryAfterSeconds(['retry-after' => '30'], 1000) === 30, 'retry-after');
check(R::retryAfterSeconds(['x-ratelimit-reset' => '1100'], 1000) === 100, 'rate limit reset');
check(R::retryAfterSeconds([], 1000) === 60, 'default back-off');
check(R::retryAfterSeconds(['retry-after' => '999999'], 1000) === 3600, 'back-off capped');
check(R::isAllowedRedirectHost('raw.githubusercontent.com'), 'raw host');
check(R::isAllowedRedirectHost('objects.githubusercontent.com'), 'objects host');
check(!R::isAllowedRedirectHost('evil.com'), 'foreign host');
check(!R::isAllowedRedirectHost('raw.githubusercontent.com.evil.com'), 'suffix trick');
check(!R::isAllowedRedirectHost('api.github.com.evil.com'), 'api suffix trick');

// Redaction
$token = 'github_pat_11ABCDEFG0123456789_abcdefghijklmnopqrstuvwxyz';
check(!str_contains(R::redact("failed with $token"), 'abcdefghijklmnop'), 'fine-grained token redacted');
check(!str_contains(R::redact('ghp_'.str_repeat('x', 36)), str_repeat('x', 36)), 'classic token redacted');
check(!str_contains((new GitHubSourceException('network', "Bearer $token"))->getMessage(), 'abcdefghijklmnop'), 'exception message redacted');

// Offers: new / dismissed / manual / updates, per platform
$paper = fn (string $id, string $name, string $version = '1.0.0') => R::validateIndexEntry($entry([
    'id' => $id, 'name' => $name, 'version' => $version, 'path' => "minecraft/$name/$id-$version.jar",
]));
$velocity = fn (string $id, string $name, string $version = '1.0.0') => R::validateIndexEntry($entry([
    'id' => $id, 'name' => $name, 'platform' => 'velocity', 'version' => $version, 'path' => "minecraft/$name/$id-$version.jar",
]));
$installedEntry = fn (array $plugin, string $version, ?string $filename = null) => [
    'id' => $plugin['id'], 'version' => $version, 'sha256' => $plugin['sha256'], 'filename' => $filename ?? $plugin['filename'],
];

$pNew = $paper('newpaper', 'NewPaper');
$pUpd = $paper('updpaper', 'UpdPaper', '2.0.0');
$pManual = $paper('manualpaper', 'ManualPaper');
$pSame = $paper('samepaper', 'SamePaper');
$vNew = $velocity('newvelo', 'NewVelo');
$all = [$pNew, $pUpd, $pManual, $pSame, $vNew];
$installedList = [$installedEntry($pUpd, '1.0.0', 'updpaper-1.0.0.jar'), $installedEntry($pSame, '1.0.0')];
$jars = ['updpaper-1.0.0.jar', $pSame['filename'], 'ManualPaper.jar', 'Vault-1.7.3.jar'];

check(R::pluginsForPlatform($all, 'paper') === [$pNew, $pUpd, $pManual, $pSame], 'paper server sees only paper plugins');
check(R::pluginsForPlatform($all, 'velocity') === [$vNew], 'velocity server sees only velocity plugins');
check(R::pluginsForPlatform($all, null) === [], 'server without platform sees nothing');
check(R::pluginsForPlatform($all, 'fabric') === [], 'unknown platform sees nothing');

check(R::pluginState($pNew, null, false, false) === 'new', 'not installed = new');
check(R::pluginState($pNew, null, true, false) === 'dismissed', 'dismissed');
check(R::pluginState($pNew, null, true, true) === 'manual', 'manual copy wins over dismissed');
check(R::pluginState($pNew, null, false, true) === 'manual', 'manual copy is not new');
check(R::pluginState($pUpd, $installedEntry($pUpd, '1.0.0'), true, false) === 'update_available', 'dismissal does not hide an update');
check(R::pluginState($pSame, $installedEntry($pSame, '1.0.0'), false, false) === 'up_to_date', 'up to date');
check(R::pluginState($pSame, ['version' => '1.0.0', 'sha256' => str_repeat('b', 64)], false, false) === 'modified', 'modified');
check(R::pluginState($pSame, $installedEntry($pSame, '2.0.0'), false, false) === 'repo_older', 'repo older');

check(R::hasUnmanagedCopy($pManual, $jars, ['updpaper-1.0.0.jar']), 'manual jar named after the plugin');
check(!R::hasUnmanagedCopy($pNew, $jars, ['updpaper-1.0.0.jar']), 'no copy of a new plugin');
check(!R::hasUnmanagedCopy($pSame, [$pSame['filename']], [$pSame['filename']]), 'our own jar is not an unmanaged copy');
check(R::hasUnmanagedCopy($pNew, ['newpaper-0.9.0.jar'], []), 'older version of the file is a copy');

$offers = R::offers($all, 'paper', $installedList, [], $jars);
check(array_column($offers['new'], 'id') === ['newpaper'], 'paper: only the really new plugin is offered');
check(array_column($offers['updates'], 'id') === ['updpaper'], 'paper: update offered');

$offers = R::offers($all, 'paper', $installedList, ['newpaper'], $jars);
check($offers['new'] === [] && count($offers['updates']) === 1, 'dismissed plugin not offered');

$offers = R::offers($all, 'velocity', [], [], []);
check(array_column($offers['new'], 'id') === ['newvelo'] && $offers['updates'] === [], 'velocity: only the velocity plugin is offered');

$offers = R::offers($all, null, [], [], []);
check($offers === ['new' => [], 'updates' => []], 'no platform: nothing offered');

// A velocity server with a paper plugin in its (odd) metadata still gets no paper offers.
$offers = R::offers($all, 'velocity', [$installedEntry($pUpd, '1.0.0')], [], []);
check($offers['updates'] === [] && array_column($offers['new'], 'id') === ['newvelo'], 'velocity: no paper update either');

check(array_column(R::pluginsToAnnounce([$pNew, $vNew], ['newpaper']), 'id') === ['newvelo'], 'already announced plugin skipped');
check(R::pluginsToAnnounce([$pNew], ['newpaper', 'other']) === [], 'nothing left to announce');
check(R::pluginsToAnnounce([$pNew], []) === [$pNew], 'announce new plugin');

check(R::navigationBadge(null) === null, 'no cache, no badge');
check(R::navigationBadge(['new' => 0, 'updates' => 0]) === null, 'nothing offered, no badge');
check(R::navigationBadge(['new' => 2, 'updates' => 0]) === ['label' => '2', 'color' => 'info', 'new' => 2, 'updates' => 0], 'only new = info');
check(R::navigationBadge(['new' => 1, 'updates' => 2])['color'] === 'warning' && R::navigationBadge(['new' => 1, 'updates' => 2])['label'] === '3', 'updates = warning, total');
check(R::navigationBadge(['new' => '1', 'updates' => 0]) === null, 'garbage in cache, no badge');

// 1.3.1: CI with branch and required workflow
$wf = fn (string $file, string $status, ?string $conclusion, array $overrides = []) => $run($status, $conclusion, array_merge(['head_branch' => 'main', 'path' => ".github/workflows/$file"], $overrides));
check(R::evaluateWorkflowRuns([$wf('build.yml', 'completed', 'success')], $sha, 'main', 'build.yml') === CiStatus::Green, 'required workflow succeeded = green');
check(R::evaluateWorkflowRuns([$wf('lint.yml', 'completed', 'success')], $sha, 'main', 'build.yml') === CiStatus::Unverified, 'required workflow missing = unverified');
check(R::evaluateWorkflowRuns([$wf('lint.yml', 'completed', 'success'), $wf('build.yml', 'in_progress', null)], $sha, 'main', 'build.yml') === CiStatus::Pending, 'required workflow running = pending');
check(R::evaluateWorkflowRuns([$wf('build.yml', 'completed', 'skipped'), $wf('lint.yml', 'completed', 'success')], $sha, 'main', 'build.yml') === CiStatus::Unverified, 'required workflow only skipped = unverified');
check(R::evaluateWorkflowRuns([$wf('build.yml', 'completed', 'success'), $wf('lint.yml', 'completed', 'failure')], $sha, 'main', 'build.yml') === CiStatus::Failed, 'other workflow failed = failed');
check(R::evaluateWorkflowRuns([$wf('BUILD.yml', 'completed', 'success')], $sha, 'main', 'build.yml') === CiStatus::Green, 'workflow file compared case-insensitively');
check(R::evaluateWorkflowRuns([$wf('build.yml', 'completed', 'success', ['path' => '.github/workflows/build.yml@refs/heads/main'])], $sha, 'main', 'build.yml') === CiStatus::Green, 'workflow path with @ref');
check(R::evaluateWorkflowRuns([$wf('build.yml', 'completed', 'success', ['head_branch' => 'other'])], $sha, 'main', 'build.yml') === CiStatus::Unverified, 'run of another branch ignored');
check(R::evaluateWorkflowRuns([$wf('x.yml', 'completed', 'success', ['head_branch' => 'other'])], $sha, 'main') === CiStatus::Unverified, 'branch checked without required workflow too');
check(R::evaluateWorkflowRuns([$wf('x.yml', 'completed', 'failure', ['head_branch' => 'other']), $wf('y.yml', 'completed', 'success')], $sha, 'main') === CiStatus::Green, 'failure on another branch ignored');
check(R::evaluateWorkflowRuns([$wf('build.yml', 'completed', 'success', ['head_sha' => str_repeat('b', 40)])], $sha, 'main', 'build.yml') === CiStatus::Unverified, 'run of another sha ignored');
check(R::evaluateWorkflowRuns([$run('completed', 'success')], $sha) === CiStatus::Green, 'old call without branch still works');
check(R::workflowFileOfRun(['path' => 'dynamic/pages/pages-build-deployment']) === null, 'dynamic workflow has no file');
check(R::workflowFileOfRun([]) === null, 'run without path');

check(R::isValidWorkflowFile('build.yml') && R::isValidWorkflowFile('ci-build.yaml'), 'workflow file ok');
check(!R::isValidWorkflowFile('.github/workflows/build.yml'), 'workflow path refused');
check(!R::isValidWorkflowFile('build') && !R::isValidWorkflowFile('../x.yml') && !R::isValidWorkflowFile(''), 'invalid workflow files');

// Settings / daemon / housekeeping helpers
check(R::isValidAutoUpdateTime('03:45') && R::isValidAutoUpdateTime('23:59:59') && R::isValidAutoUpdateTime('00:00'), 'valid times');
check(!R::isValidAutoUpdateTime('24:00') && !R::isValidAutoUpdateTime('3:45') && !R::isValidAutoUpdateTime("03:45\nX=1") && !R::isValidAutoUpdateTime('03:45 '), 'invalid times');
check(R::normalizeAutoUpdateTime('15:55') === '15:55' && R::normalizeAutoUpdateTime('2026-10-19 15:55:00') === '15:55' && R::normalizeAutoUpdateTime('2026-10-19T07:05') === '07:05' && R::normalizeAutoUpdateTime('23:59:59') === '23:59' && R::normalizeAutoUpdateTime(' 08:30 ') === '08:30', 'picker time normalized');
check(R::normalizeAutoUpdateTime('24:00') === null && R::normalizeAutoUpdateTime('2026-10-19 25:00:00') === null && R::normalizeAutoUpdateTime("15:55\nX=1") === null && R::normalizeAutoUpdateTime(null) === null && R::normalizeAutoUpdateTime('') === null && R::normalizeAutoUpdateTime('2026-10-19') === null, 'picker time rejected');
check(R::scheduleTime('03:45:00') === '03:45' && R::scheduleTime('bogus') === '00:00' && R::scheduleTime(null) === '00:00', 'schedule time with fallback');

check(R::isTemporaryUploadName('.github-0123456789ab.part') && R::isTemporaryUploadName('.modrinth-0123456789ab.part'), 'temporary upload names');
check(!R::isTemporaryUploadName('github-0123456789ab.part') && !R::isTemporaryUploadName('.github-0123.part') && !R::isTemporaryUploadName('x.jar'), 'not temporary upload names');
$now = strtotime('2026-09-27T12:00:00Z');
check(R::isStaleTemporaryUpload('.github-0123456789ab.part', '2026-09-27T10:00:00Z', $now), 'part older than an hour is stale');
check(!R::isStaleTemporaryUpload('.github-0123456789ab.part', '2026-09-27T11:30:00Z', $now), 'recent part is kept');
check(!R::isStaleTemporaryUpload('.github-0123456789ab.part', null, $now) && !R::isStaleTemporaryUpload('.github-0123456789ab.part', 'garbage', $now), 'unknown age is kept');
check(!R::isStaleTemporaryUpload('plugin.jar', '2020-01-01T00:00:00Z', $now), 'a jar is never a stale upload');

check(R::isUnknownServerResponse(404, '{"error":"The requested resource does not exist on this instance."}'), 'unknown server');
check(!R::isUnknownServerResponse(404, '{"error":"The requested resource was not found on the system."}'), 'missing file is not an unknown server');
check(!R::isUnknownServerResponse(500, 'does not exist on this instance'), 'unknown server only with 404');
check(R::isDiskSpaceResponse('{"error":"There is not enough disk space available to perform that action."}'), 'disk full');
check(!R::isDiskSpaceResponse('{"error":"An unexpected error was encountered."}'), 'other error is not disk full');

check(R::describeValue(2) === '2' && R::describeValue(['x']) === 'array', 'describe value');
check(strlen(R::describeValue(str_repeat('a', 500))) <= 35 && !str_contains(R::describeValue("a\nb\x1b"), "\n"), 'describe value short and printable');
check(throwsReason(fn () => R::parseIndex(json_encode(['schema' => str_repeat('x', 5000), 'plugins' => []])), GitHubSourceException::UNSUPPORTED_SCHEMA), 'long schema still unsupported');
try {
    R::parseIndex(json_encode(['schema' => str_repeat('x', 5000), 'plugins' => []]));
} catch (GitHubSourceException $exception) {
    check(strlen($exception->getMessage()) < 100, 'unsupported schema message is short');
}

check(R::validateIndexEntry($entry(['size' => R::MAX_JAR_BYTES])) !== null && R::validateIndexEntry($entry(['size' => 50 * 1024 * 1024 + 1])) === null, 'jar size limit 50 MB');

// Offers: old jars pending deletion are ours, not a manual copy
$pendingPlugin = ['id' => 'gdprerase-paper', 'name' => 'GdprErase', 'platform' => 'paper', 'version' => '1.5.0', 'filename' => 'gdprerase-paper-1.5.0.jar', 'sha256' => $jarSha];
$offers = R::offers([$pendingPlugin], 'paper', [], [], ['gdprerase-paper-1.4.0.jar']);
check($offers['new'] === [], 'unmanaged old jar: not offered (manual)');
$offers = R::offers([$pendingPlugin], 'paper', [], [], ['gdprerase-paper-1.4.0.jar'], ['gdprerase-paper-1.4.0.jar']);
check(array_column($offers['new'], 'id') === ['gdprerase-paper'], 'jar pending deletion counts as managed');

// Modrinth metadata and downloads
$mod = fn (array $overrides = []) => array_merge([
    'project_id' => 'AANobbMI',
    'project_slug' => 'sodium',
    'project_title' => 'Sodium',
    'version_id' => 'abcDEF12',
    'version_number' => '0.6.0',
    'filename' => 'sodium-fabric-0.6.0.jar',
    'installed_at' => '2026-09-01T00:00:00+00:00',
], $overrides);
$meta = fn (array $mods) => json_encode(['installed_mods' => $mods]);

check(M::isValidId('AANobbMI') && !M::isValidId('AANobbM') && !M::isValidId('AANobbM/') && !M::isValidId(['x']) && !M::isValidId(null), 'modrinth ids');
check(M::isValidJarFilename('Geyser-Spigot.jar') && M::isValidJarFilename('[1.21] My Plugin (v2).JAR'), 'modrinth jar names with spaces/brackets');
foreach (['', '.hidden.jar', 'a/b.jar', 'a\\b.jar', '../x.jar', 'x..jar', "x\0.jar", "x\n.jar", 'plugin.zip', 'folder', str_repeat('a', 253).'.jar'] as $bad) {
    check(!M::isValidJarFilename($bad), 'invalid modrinth file name: '.json_encode($bad));
}

$parsed = M::parseMetadata($meta([$mod(), $mod(['project_id' => 'P7dR8mSH', 'filename' => 'fabric-api.jar'])]));
check(count($parsed['entries']) === 2 && count($parsed['raw']) === 2, 'valid metadata');
foreach ([
    'project_id not a string' => ['project_id' => ['x']],
    'project_id wrong format' => ['project_id' => 'x'],
    'filename a folder' => ['filename' => 'config'],
    'filename with path' => ['filename' => '../server.jar'],
    'title not a string' => ['project_title' => 5],
    'version_id empty' => ['version_id' => ''],
    'string too long' => ['project_slug' => str_repeat('a', 300)],
] as $name => $override) {
    $parsed = M::parseMetadata($meta([$mod($override), $mod(['project_id' => 'P7dR8mSH'])]));
    check(count($parsed['entries']) === 1 && count($parsed['raw']) === 2, "invalid metadata entry skipped but kept raw: $name");
}
$parsed = M::parseMetadata($meta([$mod(), $mod(['version_number' => '0.7.0'])]));
check(count($parsed['entries']) === 1 && $parsed['entries'][0]['version_number'] === '0.6.0', 'first entry per project wins');
$parsed = M::parseMetadata($meta([$mod(['author' => 'jellysquid', 'updated_at' => '2026-09-02', 'extra' => 'x'])]));
check(($parsed['entries'][0]['author'] ?? null) === 'jellysquid' && !isset($parsed['entries'][0]['extra']), 'optional fields kept, unknown dropped from entries');
$parsed = M::parseMetadata($meta([$mod(['author' => ['x']])]));
check(!isset($parsed['entries'][0]['author']) && count($parsed['entries']) === 1, 'invalid optional field ignored');

$many = [];
for ($i = 0; $i < M::MAX_ENTRIES + 5; $i++) {
    $many[] = $mod(['project_id' => sprintf('A%07d', $i)]);
}
check(count(M::parseMetadata($meta($many))['entries']) === M::MAX_ENTRIES, 'entries capped');

$throwsUnexpected = function (callable $fn): bool {
    try {
        $fn();
    } catch (UnexpectedValueException) {
        return true;
    }

    return false;
};
check($throwsUnexpected(fn () => M::parseMetadata('{broken')), 'broken metadata json refused');
check($throwsUnexpected(fn () => M::parseMetadata('')), 'empty metadata refused');
check($throwsUnexpected(fn () => M::parseMetadata('{"installed_mods": {"a": 1}}')), 'installed_mods not a list refused');
check($throwsUnexpected(fn () => M::parseMetadata('[]')), 'metadata without installed_mods refused');
check($throwsUnexpected(fn () => M::parseMetadata(str_repeat(' ', M::MAX_METADATA_BYTES + 1))), 'oversized metadata refused');
check(M::parseMetadata('{"installed_mods": []}') === ['entries' => [], 'raw' => []], 'empty metadata list ok');

$raw = [$mod(), 'garbage', $mod(['project_id' => 'P7dR8mSH', 'filename' => 'fabric-api.jar'])];
$upd = M::upsertEntry($raw, $mod(['version_number' => '0.7.0']));
check(count($upd) === 3 && $upd[0]['version_number'] === '0.7.0' && $upd[1] === 'garbage', 'upsert replaces in place, keeps others verbatim');
$upd = M::upsertEntry($raw, $mod(['project_id' => 'NEWPROJ1']));
check(count($upd) === 4 && $upd[3]['project_id'] === 'NEWPROJ1', 'upsert appends new project');
$upd = M::upsertEntry([$mod(), $mod()], $mod(['version_number' => '0.8.0']));
check(count($upd) === 1, 'upsert collapses duplicate entries of the project');
$rem = M::removeEntry($raw, 'AANobbMI');
check(count($rem) === 2 && $rem[0] === 'garbage', 'remove keeps other entries');

check(M::isAllowedDownloadUrl('https://cdn.modrinth.com/data/AANobbMI/versions/abc/sodium.jar'), 'cdn url allowed');
foreach (['http://cdn.modrinth.com/x.jar', 'https://evil.com/x.jar', 'https://cdn.modrinth.com.evil.com/x.jar', 'https://user@cdn.modrinth.com/x.jar', 'https://cdn.modrinth.com:8443/x.jar', 'file:///etc/passwd', 'https://cdn.modrinth.com/x y.jar', 'https://127.0.0.1/x.jar', null] as $bad) {
    check(!M::isAllowedDownloadUrl($bad), 'download url refused: '.json_encode($bad));
}

$sha512 = hash('sha512', 'jar');
$file = ['url' => 'https://cdn.modrinth.com/data/x/sodium.jar', 'filename' => 'sodium.jar', 'size' => 3, 'hashes' => ['sha512' => strtoupper($sha512), 'sha1' => 'x'], 'primary' => true];
check(M::downloadSpec($file) === ['url' => $file['url'], 'filename' => 'sodium.jar', 'size' => 3, 'sha512' => $sha512], 'download spec');
foreach ([
    'no sha512' => ['hashes' => ['sha1' => 'x']],
    'bad url' => ['url' => 'https://github.com/x.jar'],
    'zip' => ['filename' => 'pack.zip'],
    'size missing' => ['size' => null],
    'size too big' => ['size' => M::MAX_DOWNLOAD_BYTES + 1],
] as $name => $override) {
    $problem = null;
    check(M::downloadSpec(array_merge($file, $override), $problem) === null && is_string($problem), "download spec refused: $name");
}

// 1.5.0: manual copies replaced with the repository version
$cA = $paper('chat', 'EthoriaChat', '1.8.1');
$cB = $paper('bags', 'EthoriaBags', '1.9.1');
$platformPlugins = [$cA, $cB];

check(R::unmanagedCopies($cA, ['EthoriaChat-1.8.0.jar', 'EthoriaBags.jar', 'Vault-1.7.3.jar'], []) === ['EthoriaChat-1.8.0.jar'], 'unmanaged copy found by name');
check(R::unmanagedCopies($cA, [$cA['filename']], [$cA['filename']]) === [], 'managed jar is not a copy');
check(R::pluginsMatchingJar('EthoriaChat.jar', $platformPlugins) === ['chat'], 'jar matches exactly one index entry');
check(R::pluginsMatchingJar('Vault-1.7.3.jar', $platformPlugins) === [], 'foreign jar matches nothing');

check(R::replaceableCopies($cA, $platformPlugins, ['EthoriaChat-1.8.0.jar', 'EthoriaBags.jar'], [], []) === ['EthoriaChat-1.8.0.jar'], 'manual copy replaceable');
check(R::replaceableCopies($cA, $platformPlugins, ['EthoriaBags.jar'], [], []) === [], 'no copy, nothing to replace');
check(R::replaceableCopies($cA, $platformPlugins, ['EthoriaChat.jar', 'EthoriaChat-1.7.0.jar'], [], []) === ['EthoriaChat.jar', 'EthoriaChat-1.7.0.jar'], 'two copies replaced together');
check(R::replaceableCopies($cA, $platformPlugins, ['EthoriaChat.jar'], [], ['EthoriaChat.jar']) === null, 'protected copy (Modrinth / symlink / refused) not replaceable');
check(R::replaceableCopies($cA, $platformPlugins, ['Ethoria Chat.jar'], [], []) === null, 'copy with an invalid file name not replaceable');
check(R::replaceableCopies($cA, $platformPlugins, ['a/EthoriaChat.jar', 'EthoriaChat/EthoriaChat-1.8.0.jar'], [], []) === [], 'jar in a sub folder is not a copy (never replaced)');
check(R::replaceableCopies($cA, $platformPlugins, ['EthoriaChat.jar', 'EthoriaChat-1.jar', 'EthoriaChat-2.jar', 'EthoriaChat-3.jar'], [], []) === null, 'more than '.R::MAX_TAKEOVER_COPIES.' copies not replaced');
check(R::replaceableCopies($cA, $platformPlugins, ['EthoriaChat-1.8.0.jar', $cA['filename']], [$cA['filename']], []) === ['EthoriaChat-1.8.0.jar'], 'copy next to an installed jar');
check(R::replaceableCopies($cA, $platformPlugins, ['EthoriaChat-1.9.0.jar'], [], []) === null, 'a copy newer than the repository version (1.8.1) is never replaced with it');
check(R::replaceableCopies($cA, $platformPlugins, ['EthoriaChat-2.jar'], [], []) === null, 'a newer short version in the name counts too');
check(R::replaceableCopies($cA, $platformPlugins, ['EthoriaChat-1.8.1.jar'], [], []) === ['EthoriaChat-1.8.1.jar'], 'a copy of the same version is replaceable');
check(R::replaceableCopies($cA, $platformPlugins, ['EthoriaChat-1.8.1-SNAPSHOT.jar'], [], []) === ['EthoriaChat-1.8.1-SNAPSHOT.jar'], 'a snapshot of the repository version is replaceable');
check(!R::isNewerThanRepository('EthoriaChat.jar', $cA), 'a copy without a version in its name is not "newer"');

// Refusals the page explains to the user are not written to the error log; real failures are.
check((new GitHubSourceException(GitHubSourceException::CI_NOT_GREEN, 'CI pending'))->isExpectedRefusal(), 'CI not green: shown on the page, not logged');
check((new GitHubSourceException(GitHubSourceException::STATE_CHANGED, 'installed meanwhile'))->isExpectedRefusal(), 'page out of date: not logged');
check(!(new GitHubSourceException(GitHubSourceException::CHECKSUM_MISMATCH, 'bad jar'))->isExpectedRefusal(), 'checksum mismatch is still logged');
check(!(new GitHubSourceException(GitHubSourceException::MANUAL_COPY, 'copy'))->isExpectedRefusal(), 'a manual copy that can\'t be replaced is still logged');

// One jar that looks like two index entries: whose is it? Never replaced.
$amb1 = $paper('chat-core', 'ChatPlus', '1.0.0');
$amb2 = R::validateIndexEntry($entry(['id' => 'chatplus', 'name' => 'Other', 'version' => '2.0.0', 'path' => 'minecraft/x/chatplus-2.0.0.jar']));
check($amb1 !== null && $amb2 !== null, 'ambiguous fixtures valid');
$ambAll = [$amb1, $amb2];
check(R::pluginsMatchingJar('ChatPlus.jar', $ambAll) === ['chat-core', 'chatplus'], 'ambiguous jar matches two entries');
check(R::replaceableCopies($amb2, $ambAll, ['ChatPlus.jar'], [], []) === null, 'ambiguous copy not replaceable (entry b)');
check(R::replaceableCopies($amb1, $ambAll, ['ChatPlus.jar'], [], []) === null, 'ambiguous copy not replaceable (entry a)');
// The other platform's entries don't count: only the server's platform is passed.
check(R::replaceableCopies($cA, [$cA], ['EthoriaChat.jar'], [], []) === ['EthoriaChat.jar'], 'only the platform entries are compared');

check(R::versionFromJarName('EthoriaChat-1.8.0.jar') === '1.8.0' && R::versionFromJarName('EthoriaChat-v2.1-SNAPSHOT.jar') === '2.1' && R::versionFromJarName('gdprerase_paper_1.4.0+b12.jar') === '1.4.0', 'version from file name');
check(R::versionFromJarName('EthoriaChat.jar') === null && R::versionFromJarName('EthoriaChat-1.8.0.zip') === null, 'no version in file name');

check(R::pluginState($cA, null, false, true, true) === 'replace_manual', 'manual copy + replaceable = replace_manual');
check(R::pluginState($cA, null, true, true, true) === 'manual', 'hidden plugin: manual copy is never replaced');
check(R::pluginState($cA, null, false, true, false) === 'manual', 'not replaceable (or setting off): manual as in 1.4.1');
check(R::pluginState($cA, null, false, false, true) === 'new', 'replaceable without a copy is just new');
check(R::pluginState($cA, ['version' => '1.0.0', 'sha256' => $cA['sha256']], false, false, true) === 'update_available', 'installed: replaceable flag ignored');

$offers = R::offers([$cA, $cB], 'paper', [], [], ['EthoriaChat-1.8.0.jar'], [], ['chat']);
check(array_column($offers['updates'], 'id') === ['chat'] && array_column($offers['new'], 'id') === ['bags'], 'replacement counts as an update');
$offers = R::offers([$cA, $cB], 'paper', [], [], ['EthoriaChat-1.8.0.jar']);
check($offers['updates'] === [] && array_column($offers['new'], 'id') === ['bags'], 'setting off: manual copy neither new nor update');
$offers = R::offers([$cA, $cB], 'paper', [], ['chat'], ['EthoriaChat-1.8.0.jar'], [], ['chat']);
check($offers['updates'] === [], 'hidden plugin not counted as replacement');
$offers = R::offers([$cA, $cB], 'velocity', [], [], ['EthoriaChat-1.8.0.jar'], [], ['chat']);
check($offers['updates'] === [], 'other platform: no replacement');

// Plugin descriptors inside the jar
check(R::pluginYmlName("name: EthoriaChat\nversion: 1.8.0\n") === 'EthoriaChat', 'plugin.yml name');
check(R::pluginYmlName("main: x.Y\nname: 'Ethoria Chat' # comment\n") === 'Ethoria Chat', 'quoted name with comment');
check(R::pluginYmlName("commands:\n  chat:\n    name: nested\n") === null, 'nested name is not the plugin name');
check(R::pluginYmlName("version: 1.0\n") === null && R::pluginYmlName("name:\n") === null, 'no name');
check(R::pluginYmlName('name: '.str_repeat('x', 200)."\n") === null && R::pluginYmlName(str_repeat('#', R::MAX_DESCRIPTOR_BYTES + 1)) === null, 'too long name / descriptor');

$tmpJars = [];
$makeJar = function (array $entries) use (&$tmpJars): string {
    $path = tempnam(sys_get_temp_dir(), 'gh-test-');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    $tmpJars[] = $path;

    return $path;
};

$paperJar = $makeJar(['plugin.yml' => "name: EthoriaChat\nversion: 1.8.1\nmain: cz.ethoria.Chat\n", 'cz/ethoria/Chat.class' => 'x']);
$paperPluginJar = $makeJar(['paper-plugin.yml' => "name: EthoriaChat\nversion: 1.8.1\n"]);
$otherJar = $makeJar(['plugin.yml' => "name: EthoriaBags\nversion: 1.0.0\n"]);
$velocityJar = $makeJar(['velocity-plugin.json' => json_encode(['id' => 'ethoriaclickproxy', 'name' => 'EthoriaClickProxy', 'version' => '1.2.0'])]);
$emptyJar = $makeJar(['README.txt' => 'nothing']);
$notZip = tempnam(sys_get_temp_dir(), 'gh-test-');
file_put_contents($notZip, 'not a zip');
$tmpJars[] = $notZip;

check(R::jarDescriptorNames($paperJar, 'paper') === ['ethoriachat'], 'paper jar: plugin.yml name');
check(R::jarDescriptorNames($paperPluginJar, 'paper') === ['ethoriachat'], 'paper jar: paper-plugin.yml name');
check(R::jarDescriptorNames($velocityJar, 'velocity') === ['ethoriaclickproxy'], 'velocity jar: velocity-plugin.json id');
$problem = null;
check(R::jarDescriptorNames($velocityJar, 'paper', $problem) === null && is_string($problem), 'velocity jar has no paper descriptor');
$problem = null;
check(R::jarDescriptorNames($paperJar, 'velocity', $problem) === null && is_string($problem), 'paper jar has no velocity descriptor');
$problem = null;
check(R::jarDescriptorNames($emptyJar, 'paper', $problem) === null && str_contains((string) $problem, 'plugin.yml'), 'jar without descriptor');
$problem = null;
check(R::jarDescriptorNames($notZip, 'paper', $problem) === null && str_contains((string) $problem, 'zip'), 'not a zip');

check(R::sameDescriptor(['ethoriachat'], ['ethoriachat']), 'same plugin name');
check(!R::sameDescriptor(['ethoriachat'], ['ethoriabags']) && !R::sameDescriptor([], ['ethoriachat']) && !R::sameDescriptor([], []), 'different / missing plugin name');
check(R::sameDescriptor(R::jarDescriptorNames($paperPluginJar, 'paper') ?? [], R::jarDescriptorNames($paperJar, 'paper') ?? []), 'paper-plugin.yml and plugin.yml of the same plugin');
check(!R::sameDescriptor(R::jarDescriptorNames($otherJar, 'paper') ?? [], R::jarDescriptorNames($paperJar, 'paper') ?? []), 'another plugin by its plugin.yml');

// 1.9.0: what a jar declares (name and version) against its index entry
$d = R::jarDescriptor($paperJar, 'paper');
check($d !== null && $d['names'] === ['ethoriachat'] && $d['versions'] === ['1.8.1'], 'descriptor: paper name and version');
check(R::descriptorMismatch($d, ['name' => 'EthoriaChat', 'version' => '1.8.1']) === null, 'descriptor matches its entry');
check(str_contains((string) R::descriptorMismatch($d, ['name' => 'EthoriaChat', 'version' => '1.8.2']), 'version'), 'descriptor: other version refused');
check(str_contains((string) R::descriptorMismatch($d, ['name' => 'EthoriaBags', 'version' => '1.8.1']), 'ethoriachat'), 'descriptor: other plugin refused');
$dv = R::jarDescriptor($velocityJar, 'velocity');
check($dv !== null && in_array('ethoriaclickproxy', $dv['labels'], true) && $dv['versions'] === ['1.2.0'], 'descriptor: velocity id, name and version');
check(R::descriptorMismatch($dv, ['name' => 'EthoriaClickProxy', 'version' => '1.2.0']) === null, 'velocity descriptor matches its display name');
check(R::jarDescriptor($emptyJar, 'paper') === null, 'descriptor: none');
$noVersion = $makeJar(['plugin.yml' => "name: EthoriaChat\n"]);
check(str_contains((string) R::descriptorMismatch(R::jarDescriptor($noVersion, 'paper') ?? ['names' => [], 'labels' => ['ethoriachat'], 'versions' => []], ['name' => 'EthoriaChat', 'version' => '1.0.0']), 'no version'), 'descriptor without version refused');
$twoVersions = $makeJar(['plugin.yml' => "name: EthoriaChat\nversion: 1.0.0\n", 'paper-plugin.yml' => "name: EthoriaChat\nversion: '1.0.1'\n"]);
check(R::descriptorMismatch(R::jarDescriptor($twoVersions, 'paper') ?? [], ['name' => 'EthoriaChat', 'version' => '1.0.1']) !== null, 'descriptors with two versions refused');
check(R::pluginYmlValue("name: X\nversion: '1.2.3' # c\n", 'version') === '1.2.3', 'plugin.yml version');

foreach ($tmpJars as $path) {
    @unlink($path);
}

// ------------------------------------------------------------------
// 1.6.0: ids unique per platform, earlier ids (previous_ids)
// ------------------------------------------------------------------

// The same id on both platforms is two plugins; twice on one platform is still a duplicate.
$votePaper = $entry(['id' => 'ethoriavote', 'name' => 'EthoriaVote', 'path' => 'minecraft/EthoriaVote/paper/releases/EthoriaVote-1.0.1.jar', 'previous_ids' => ['ethoriavote-paper']]);
$voteVelocity = $entry(['id' => 'ethoriavote', 'name' => 'EthoriaVote', 'platform' => 'velocity', 'path' => 'minecraft/EthoriaVote/velocity/releases/EthoriaVote-1.0.1.jar', 'previous_ids' => ['ethoriavote-velocity']]);
$result = R::parseIndex($index([$votePaper, $voteVelocity]));
check(count($result['plugins']) === 2 && $result['problems'] === [], 'same id on paper and velocity: both kept');
check($result['plugins'][0]['previous_ids'] === ['ethoriavote-paper'] && $result['plugins'][1]['previous_ids'] === ['ethoriavote-velocity'], 'previous_ids kept per entry');
check(array_column(R::pluginsForPlatform($result['plugins'], 'velocity'), 'platform') === ['velocity'], 'velocity server sees only the velocity entry of the shared id');
$result = R::parseIndex($index([$votePaper, $entry(['id' => 'ethoriavote', 'name' => 'EthoriaVote', 'path' => 'x/Other-1.0.0.jar'])]));
check(count($result['plugins']) === 1 && str_contains($result['problems'][0], 'duplicate id ethoriavote for paper'), 'same id twice on one platform: second skipped');

// Old index without previous_ids: unchanged, entries get an empty list.
$result = R::parseIndex($index([$entry()]));
check($result['plugins'][0]['previous_ids'] === [] && $result['problems'] === [], 'no previous_ids: empty list, no problem');

$invalidPrevious = [
    'not a list' => ['previous_ids' => 'gdprerase-old'],
    'object' => ['previous_ids' => ['a' => 'gdprerase-old']],
    'not a string' => ['previous_ids' => [1]],
    'bad id' => ['previous_ids' => ['../x']],
    'own id' => ['previous_ids' => ['gdprerase-paper']],
    'too many' => ['previous_ids' => array_map(fn ($i) => "old$i", range(1, R::MAX_PREVIOUS_IDS + 1))],
];
foreach ($invalidPrevious as $name => $override) {
    $result = R::parseIndex($index([$entry($override)]));
    check($result['plugins'] === [] && str_contains($result['problems'][0] ?? '', 'invalid previous_ids'), "invalid previous_ids skipped: $name");
}
$result = R::parseIndex($index([$entry(['previous_ids' => ['old', 'old']])]));
check($result['plugins'][0]['previous_ids'] === ['old'], 'duplicate previous id listed once');

// An earlier id that is the current id of another entry of the same platform: ignored (that plugin keeps it).
$result = R::parseIndex($index([
    $entry(['id' => 'a', 'previous_ids' => ['b', 'a-old']]),
    $entry(['id' => 'b', 'path' => 'x/B-1.0.0.jar']),
]));
check(count($result['plugins']) === 2 && $result['plugins'][0]['previous_ids'] === ['a-old'] && count($result['problems']) === 1 && str_contains($result['problems'][0], 'previous id b of a'), 'previous id = current id of another plugin: ignored');
// ... but the current id of a plugin of the other platform doesn't matter.
$result = R::parseIndex($index([
    $entry(['id' => 'a', 'previous_ids' => ['b']]),
    $entry(['id' => 'b', 'platform' => 'velocity', 'path' => 'x/B-1.0.0.jar']),
]));
check($result['plugins'][0]['previous_ids'] === ['b'] && $result['problems'] === [], 'previous id = id on the other platform: kept');
// Claimed by two entries of one platform: ignored for both.
$result = R::parseIndex($index([
    $entry(['id' => 'a', 'previous_ids' => ['old']]),
    $entry(['id' => 'b', 'path' => 'x/B-1.0.0.jar', 'previous_ids' => ['old', 'b-old']]),
    $entry(['id' => 'c', 'platform' => 'velocity', 'path' => 'x/C-1.0.0.jar', 'previous_ids' => ['old']]),
]));
check($result['plugins'][0]['previous_ids'] === [] && $result['plugins'][1]['previous_ids'] === ['b-old'] && $result['plugins'][2]['previous_ids'] === ['old'] && count($result['problems']) === 2, 'previous id claimed twice on one platform: ignored there only');

// Which installed entry is the plugin
$vp = R::parseIndex($index([$votePaper]))['plugins'][0];
$old = ['id' => 'ethoriavote-paper', 'platform' => 'paper', 'version' => '1.0.0', 'sha256' => $vp['sha256'], 'filename' => 'ethoriavote-paper-1.0.0.jar'];
$cur = ['id' => 'ethoriavote', 'platform' => 'paper', 'version' => '1.0.1', 'sha256' => $vp['sha256'], 'filename' => 'EthoriaVote-1.0.1.jar'];
check(R::installedEntryFor([$old], $vp) === $old, 'installed under the earlier id = this plugin');
check(R::installedEntryFor([$old, $cur], $vp) === $cur && R::installedEntryFor([$cur, $old], $vp) === $cur, 'the current id wins over an earlier one');
check(R::installedEntryFor([$old], $entry(['id' => 'ethoriavote'])) === null, 'without previous_ids the old id is another plugin (as before 1.6.0)');
check(R::installedEntryFor([['platform' => 'velocity'] + $old], $vp) === null, 'an entry recorded for the other platform is never this plugin');
check(R::installedEntryFor([['platform' => ''] + $old], $vp) !== null, 'an entry without a recorded platform still matches');
check(R::installedEntryFor([['platform' => 'velocity'] + $cur], $vp) === null, 'same id, other platform: not this plugin');

check(R::isListed($vp, ['ethoriavote-paper']) && R::isListed($vp, ['ethoriavote']) && !R::isListed($vp, ['ethoriavote-velocity']), 'stored ids: current and earlier id count');
check(R::idsOf($vp) === ['ethoriavote', 'ethoriavote-paper'] && R::idsOf(['id' => 'x']) === ['x'], 'ids of an entry');

// States and offers with an earlier id: up to date / update, never "new" next to the old install
$vpNewer = ['version' => '1.1.0'] + $vp;
check(R::pluginState($vp, R::installedEntryFor([$old], $vp), false, false) === 'update_available', 'old id, older version: update available');
check(R::pluginState($vp, R::installedEntryFor([['version' => '1.4.0'] + $old], $vp), false, false) === 'up_to_date', 'old id, same version and jar: up to date');
$offers = R::offers([$vpNewer], 'paper', [$old], [], [$old['filename']]);
check($offers['new'] === [] && array_column($offers['updates'], 'id') === ['ethoriavote'], 'offers: installed under the old id counts as an update, not new');
$offers = R::offers([['version' => '1.0.0'] + $vp], 'paper', [$old], [], [$old['filename']]);
check($offers === ['new' => [], 'updates' => []], 'offers: installed under the old id and current: nothing offered');
$offers = R::offers([$vp], 'paper', [], ['ethoriavote-paper'], []);
check($offers['new'] === [], 'offers: hidden under the old id stays hidden');
check(R::pluginsToAnnounce([$vp], ['ethoriavote-paper']) === [], 'announced under the old id: not announced again');
$voteV = R::parseIndex($index([$voteVelocity]))['plugins'][0];
$offers = R::offers([$vp, $voteV], 'velocity', [['id' => 'ethoriavote-velocity', 'platform' => 'velocity', 'version' => '1.0.0', 'sha256' => $jarSha, 'filename' => 'ethoriavote-velocity-1.0.0.jar']], [], ['ethoriavote-velocity-1.0.0.jar']);
check($offers['new'] === [] && count($offers['updates']) === 1 && $offers['updates'][0]['platform'] === 'velocity', 'velocity server: its own entry of the shared id');
// Old index (no previous_ids) with the old ids: exactly as before.
$offers = R::offers([$entry(['id' => 'ethoriavote-paper', 'version' => '1.0.1'])], 'paper', [$old], [], [$old['filename']]);
check($offers['new'] === [] && count($offers['updates']) === 1, 'old index: installed plugin updated as before');

// Converting the metadata to the current ids
$other = ['id' => 'ethoriachat', 'platform' => 'paper', 'version' => '1.0.0', 'sha256' => $jarSha, 'filename' => 'EthoriaChat-1.0.0.jar'];
$migration = R::migrateInstalledIds([$other, $old], [$vp]);
check($migration['renamed'] === ['ethoriavote-paper' => 'ethoriavote'] && array_column($migration['installed'], 'id') === ['ethoriachat', 'ethoriavote'], 'old id converted, order kept');
check(array_diff_key($migration['installed'][1], ['id' => 1]) === array_diff_key($old, ['id' => 1]), 'only the id changes');
check(R::migrateInstalledIds([$cur, $old], [$vp])['renamed'] === [], 'current id already recorded: earlier entry left alone');
check(R::migrateInstalledIds([['platform' => 'velocity'] + $cur, $old], [$vp])['renamed'] === [], 'new id taken by an entry of another platform: left alone');
check(R::migrateInstalledIds([$old], [$entry(['id' => 'ethoriavote'])])['renamed'] === [], 'no previous_ids: nothing converted');
check(R::migrateInstalledIds([$cur], [$vp])['renamed'] === [], 'already current: nothing to do');

check(R::storedIdRenames(['ethoriavote-paper', 'other'], [$vp]) === ['ethoriavote-paper' => 'ethoriavote'], 'stored offers: old id mapped');
check(R::storedIdRenames(['ethoriavote'], [$vp]) === [] && R::storedIdRenames([], [$vp]) === [], 'stored offers: nothing to map');
check(R::hasPreviousIds([$vp]) && !R::hasPreviousIds([$entry()]) && !R::hasPreviousIds([]), 'has previous ids');

// ------------------------------------------------------------------
// 1.9.0: supply chain hardening
// ------------------------------------------------------------------

// Only GitHub Actions runs of exactly this repository count.
$repoRun = fn (string $repo, string $conclusion = 'success') => $wf('build.yml', 'completed', $conclusion, ['repository' => ['full_name' => $repo]]);
check(R::evaluateWorkflowRuns([$repoRun('Martindob/Ethoria.cz')], $sha, 'main', 'build.yml', 'Martindob/Ethoria.cz') === CiStatus::Green, 'run of the repository counts');
check(R::evaluateWorkflowRuns([$repoRun('martindob/ethoria.cz')], $sha, 'main', 'build.yml', 'Martindob/Ethoria.cz') === CiStatus::Green, 'repository compared case-insensitively');
check(R::evaluateWorkflowRuns([$repoRun('evil/Ethoria.cz')], $sha, 'main', 'build.yml', 'Martindob/Ethoria.cz') === CiStatus::Unverified, 'run of another repository ignored');
check(R::evaluateWorkflowRuns([$wf('build.yml', 'completed', 'success')], $sha, 'main', 'build.yml', 'Martindob/Ethoria.cz') === CiStatus::Unverified, 'run without repository ignored when one is required');
check(R::evaluateWorkflowRuns([$wf('build.yml', 'completed', 'success', ['path' => 'dynamic/dependabot/dependabot-updates'])], $sha, 'main', 'build.yml') === CiStatus::Unverified, 'a dynamic (non-file) run is never the required workflow');
check(R::evaluateWorkflowRuns([$wf('build.yml', 'completed', 'success', ['event' => 'pull_request_target'])], $sha, 'main', 'build.yml') === CiStatus::Unverified, 'pull_request_target never counts');
check(R::evaluateWorkflowRuns([$wf('build.yml', 'completed', 'success', ['event' => 'workflow_run'])], $sha, 'main', 'build.yml') === CiStatus::Unverified, 'workflow_run never counts');
// A second workflow that calls itself "Build" (another file) can't stand in for build.yml.
check(R::evaluateWorkflowRuns([$wf('fake.yml', 'completed', 'success', ['name' => 'Build'])], $sha, 'main', 'build.yml') === CiStatus::Unverified, 'same workflow name, other file: not the required workflow');

$created = $wf('build.yml', 'completed', 'success', ['created_at' => '2026-11-23T01:00:00Z', 'workflow_id' => 7, 'run_number' => 5]);
check(R::requiredRunCreatedAt([$created], $sha, 'main', 'build.yml') === strtotime('2026-11-23T01:00:00Z'), 'creation time of the required run');
check(R::requiredRunCreatedAt([$wf('lint.yml', 'completed', 'success', ['created_at' => '2026-11-23T01:00:00Z'])], $sha, 'main', 'build.yml') === null, 'no required run, no time');
check(R::requiredRunCreatedAt([$wf('build.yml', 'in_progress', null, ['created_at' => '2026-11-23T01:00:00Z'])], $sha, 'main', 'build.yml') === null, 'running required run, no time');
check(R::requiredRunCreatedAt([$created, ['run_number' => 6, 'created_at' => '2026-11-23T05:00:00Z'] + $created], $sha, 'main', 'build.yml') === strtotime('2026-11-23T05:00:00Z'), 'newest run of the workflow decides');

// Redirects: exactly GitHub's content hosts.
check(R::isAllowedRedirectHost('codeload.github.com') && R::isAllowedRedirectHost('RAW.githubusercontent.com'), 'listed content hosts');
check(!R::isAllowedRedirectHost('user-images.githubusercontent.com') && !R::isAllowedRedirectHost('evil.githubusercontent.com'), 'other githubusercontent hosts refused (1.9.0)');

// Git blob SHA and the commit's tree.
check(R::gitBlobSha('jar') === '19ecfe54a4d780537e1ad1d22d2768701a968157', 'git blob sha (git hash-object)');
$listing = R::parseDirectoryListing([
    ['name' => 'X-1.0.0.jar', 'type' => 'file', 'sha' => R::gitBlobSha('jar'), 'size' => 3],
    ['name' => 'sub', 'type' => 'dir', 'sha' => str_repeat('c', 40), 'size' => 0],
]);
check($listing === ['X-1.0.0.jar' => ['sha' => R::gitBlobSha('jar'), 'size' => 3]], 'directory listing: files only');
check(R::parseDirectoryListing(['name' => 'x']) === null && R::parseDirectoryListing([['name' => 'a', 'type' => 'file', 'sha' => 'zz', 'size' => 1]]) === null && R::parseDirectoryListing('x') === null, 'directory listing: invalid answers');
check(R::treeMismatch('jar', 'X-1.0.0.jar', $listing) === null, 'tree: matching file');
check(R::treeMismatch('jaR', 'X-1.0.0.jar', $listing) !== null, 'tree: other content, same size');
check(R::treeMismatch('jars', 'X-1.0.0.jar', $listing) !== null, 'tree: other size');
check(R::treeMismatch('jar', 'Y-1.0.0.jar', $listing) !== null, 'tree: file not in the tree');

// Logins, allowlist, quarantine setting.
check(R::isValidLogin('Martindob') && R::isValidLogin('a-b') && R::isValidLogin('github-actions[bot]'), 'logins');
check(!R::isValidLogin('-a') && !R::isValidLogin('a--b') && !R::isValidLogin('a b') && !R::isValidLogin(str_repeat('a', 40)) && !R::isValidLogin(''), 'invalid logins');
check(R::parseAllowlist('') === [] && R::parseAllowlist(" Martindob, arzinnn\nzTeeCY;martindob ") === ['martindob', 'arzinnn', 'zteecy'], 'allowlist parsed, lower case, unique');
check(R::parseAllowlist('ok, not ok!') === null && R::parseAllowlist(implode(',', array_map(fn ($i) => "u$i", range(1, 51)))) === null && R::parseAllowlist(null) === null, 'invalid allowlist');
check(R::normalizeQuarantineHours('2') === 2 && R::normalizeQuarantineHours(0) === 0 && R::normalizeQuarantineHours('168') === 168, 'quarantine hours');
check(R::normalizeQuarantineHours('169') === null && R::normalizeQuarantineHours('-1') === null && R::normalizeQuarantineHours('1.5') === null && R::normalizeQuarantineHours(null) === null, 'invalid quarantine hours');

// Commit lists.
$apiCommit = fn (string $sha, string $date, ?string $author = 'Martindob', ?string $committer = 'Martindob') => [
    'sha' => $sha,
    'commit' => ['author' => ['date' => $date], 'committer' => ['date' => $date]],
    'author' => $author === null ? null : ['login' => $author],
    'committer' => $committer === null ? null : ['login' => $committer],
];
$parsed = R::parseCommitList([$apiCommit(str_repeat('1', 40), '2026-11-23T01:00:00Z', null, 'web-flow')]);
check($parsed === [['sha' => str_repeat('1', 40), 'time' => strtotime('2026-11-23T01:00:00Z'), 'author' => null, 'committer' => 'web-flow', 'author_email' => null, 'committer_email' => null]], 'commit list parsed');
$withEmail = $apiCommit(str_repeat('2', 40), '2026-11-23T01:00:00Z', null, null);
$withEmail['commit']['author']['email'] = 'NoReply@Anthropic.com';
$withEmail['commit']['committer']['email'] = 'noreply@github.com';
$parsed = R::parseCommitList([$withEmail])[0];
check($parsed['author_email'] === 'noreply@anthropic.com' && $parsed['committer_email'] === 'noreply@github.com', 'commit e-mails parsed, lower case');
$backdated = $apiCommit(str_repeat('1', 40), '2020-01-01T00:00:00Z');
$backdated['commit']['committer']['date'] = '2026-11-23T02:00:00Z';
check(R::parseCommitList([$backdated])[0]['time'] === strtotime('2026-11-23T02:00:00Z'), 'commit time: later of author and committer date');
check(R::parseCommitList([['sha' => 'x']]) === null && R::parseCommitList('x') === null, 'invalid commit list');

$commit = fn (string $sha, int $time, ?string $author = 'martindob', ?string $committer = 'martindob') => ['sha' => $sha, 'time' => $time, 'author' => $author, 'committer' => $committer];
check(R::commitAuthorProblem($commit($sha, 0), ['martindob']) === null, 'allowed author');
check(R::commitAuthorProblem($commit($sha, 0, 'Martindob', 'web-flow'), ['martindob']) === null && R::commitAuthorProblem($commit($sha, 0, 'martindob', 'github-actions[bot]'), ['martindob']) === null, 'GitHub as committer');
check(R::commitAuthorProblem($commit($sha, 0, 'mallory'), ['martindob']) !== null, 'other author refused');
check(R::commitAuthorProblem($commit($sha, 0, null), ['martindob']) !== null, 'author without account refused');
check(R::commitAuthorProblem($commit($sha, 0, 'martindob', 'mallory'), ['martindob']) !== null, 'other committer refused');

// Owner's default (23. 11. 2026): contributors by login, Claude by login or - when GitHub links no account - by e-mail.
$default = R::parseAllowlist('Martindob,arzinnn,zTeeCY,claude,noreply@anthropic.com');
check($default === ['martindob', 'arzinnn', 'zteecy', 'claude', 'noreply@anthropic.com'], 'default allowlist parsed (logins and e-mail)');
$claudeCommit = ['sha' => $sha, 'time' => 0, 'author' => null, 'committer' => null, 'author_email' => 'noreply@anthropic.com', 'committer_email' => 'noreply@anthropic.com'];
check(R::commitAuthorProblem($claudeCommit, $default) === null, 'Claude commit without GitHub account: allowed by e-mail');
check(R::commitAuthorProblem(['author' => 'claude', 'committer' => 'claude'] + $claudeCommit, $default) === null, 'Claude commit with login claude: allowed');
check(R::commitAuthorProblem(['committer' => 'zTeeCY', 'committer_email' => null] + $claudeCommit, $default) === null, 'Claude commit committed by a contributor: allowed');
check(R::commitAuthorProblem(['author' => 'mallory'] + $claudeCommit, $default) !== null, 'resolved login decides, not the e-mail');
check(R::commitAuthorProblem(['author_email' => 'x@example.com'] + $claudeCommit, $default) !== null, 'unknown e-mail without account refused');
check(R::commitAuthorProblem(['author' => 'arzinnn', 'committer' => null, 'committer_email' => 'noreply@github.com'] + $claudeCommit, $default) === null, 'rebase by GitHub (GitHub <noreply@github.com>) of an allowed author');
check(R::commitAuthorProblem(['author' => 'mallory', 'committer' => 'web-flow'] + $claudeCommit, $default) !== null, 'GitHub as committer only counts with an allowed author');
check(R::parseAllowlist('a@b') === null && R::isValidEmail('noreply@anthropic.com') && !R::isValidEmail('a b@c.d'), 'e-mail entries');

// The jars of a commit's tree: one request per commit.
$tree = ['sha' => $sha, 'truncated' => false, 'tree' => [
    ['path' => 'minecraft', 'type' => 'tree', 'sha' => str_repeat('d', 40)],
    ['path' => 'minecraft/A/releases/A-1.0.0.jar', 'type' => 'blob', 'sha' => R::gitBlobSha('jar'), 'size' => 3],
    ['path' => 'minecraft/A/src/Main.java', 'type' => 'blob', 'sha' => str_repeat('e', 40), 'size' => 10],
    ['path' => 'minecraft/B/paper/releases/B-2.0.0.jar', 'type' => 'blob', 'sha' => str_repeat('f', 40), 'size' => 5],
]];
$jars = R::parseTreeJars($tree);
check($jars !== null && array_keys($jars) === ['minecraft/A/releases/A-1.0.0.jar', 'minecraft/B/paper/releases/B-2.0.0.jar'], 'tree: only jars kept');
check(R::treeDirectory($jars ?? [], 'minecraft/A/releases') === ['A-1.0.0.jar' => ['sha' => R::gitBlobSha('jar'), 'size' => 3]], 'tree: one directory');
check(R::treeMismatch('jar', 'A-1.0.0.jar', R::treeDirectory($jars ?? [], 'minecraft/A/releases')) === null, 'tree: jar matches its blob');
check(R::parseTreeJars(['truncated' => true] + $tree) === null && R::parseTreeJars(['tree' => []]) === null, 'truncated / incomplete tree: not used');

// Choosing the commit of the nightly update (owner, 23. 11. 2026): newest commit older than the quarantine with green
// CI on exactly that SHA - walking back from a head that is too young.
$now = strtotime('2026-11-24T03:55:00Z');
$h = 3600;
$c = fn (int $n) => str_repeat(dechex($n), 40);
$history = [
    $commit($c(1), $now - 1 * $h),            // head, 1 h old
    $commit($c(2), $now - 90 * 60),           // 1.5 h
    $commit($c(3), $now - 3 * $h),            // 3 h, CI red
    $commit($c(4), $now - 4 * $h),            // 4 h, no CI of its own (pushed together with c3)
    $commit($c(5), $now - 5 * $h),            // 5 h, green
    $commit($c(6), $now - 9 * $h),            // 9 h, green
];
$ci = [
    $c(1) => ['ci' => CiStatus::Green, 'tested_at' => $now - 1 * $h],
    $c(2) => ['ci' => CiStatus::Green, 'tested_at' => $now - 80 * 60],
    $c(3) => ['ci' => CiStatus::Failed, 'tested_at' => null],
    $c(4) => ['ci' => CiStatus::Unverified, 'tested_at' => null],
    $c(5) => ['ci' => CiStatus::Green, 'tested_at' => $now - 5 * $h],
    $c(6) => ['ci' => CiStatus::Green, 'tested_at' => $now - 9 * $h],
];
$asked = [];
$ciOf = function (string $s) use ($ci, &$asked) {
    $asked[] = $s;

    return $ci[$s];
};
$pick = R::selectAutoUpdateCommit($history, $ciOf, $now, 2 * $h);
check($pick['sha'] === $c(5) && $pick['held_back'] === 2 && $pick['not_green'] === 2 && $pick['refused'] === [], 'head too young: newest older green commit (red and unverified ones skipped)');
check($asked === [$c(3), $c(4), $c(5)], 'CI only asked for commits old enough');
check(R::selectAutoUpdateCommit($history, $ciOf, $now, 0)['sha'] === $c(1), 'quarantine off: head');
check(R::selectAutoUpdateCommit($history, $ciOf, $now, 30 * 60)['sha'] === $c(1), 'short quarantine: head old enough');
check(R::selectAutoUpdateCommit($history, $ciOf, $now, 10 * $h)['sha'] === null, 'nothing old enough: no commit');
// A back-dated commit: the commit date says 9 h, but GitHub created its CI run 30 minutes ago.
$sneaky = [$commit($c(7), $now - 9 * $h)];
$pick = R::selectAutoUpdateCommit($sneaky, fn () => ['ci' => CiStatus::Green, 'tested_at' => $now - 30 * 60], $now, 2 * $h);
check($pick['sha'] === null && $pick['held_back'] === 1, 'back-dated commit: CI run creation time counts');
// ... or this panel saw it as the head 30 minutes ago.
$pick = R::selectAutoUpdateCommit($sneaky, fn () => ['ci' => CiStatus::Green, 'tested_at' => $now - 9 * $h], $now, 2 * $h, [$c(7) => $now - 30 * 60]);
check($pick['sha'] === null, 'back-dated commit: first sighting counts');
check(R::selectAutoUpdateCommit($history, fn () => ['ci' => CiStatus::Green, 'tested_at' => null], $now, 2 * $h)['sha'] === null, 'green without a required run time: not used');
check(R::selectAutoUpdateCommit($history, $ciOf, $now, 2 * $h, [], [], null, 2)['sha'] === null, 'at most N CI requests');

// Author allowlist over every commit since the last deployed one.
$authored = [
    $commit($c(1), $now - 5 * $h),
    $commit($c(2), $now - 6 * $h, 'mallory'),
    $commit($c(3), $now - 7 * $h),
    $commit($c(4), $now - 8 * $h),
];
$green = fn () => ['ci' => CiStatus::Green, 'tested_at' => $now - 10 * $h];
$pick = R::selectAutoUpdateCommit($authored, $green, $now, 2 * $h, [], ['martindob'], $c(4));
check($pick['sha'] === $c(3) && count($pick['refused']) === 2 && !$pick['range_check'], 'commit of another author in between: the newest commit below it');
check(R::selectAutoUpdateCommit($authored, $green, $now, 2 * $h, [], ['martindob', 'mallory'], $c(4))['sha'] === $c(1), 'all authors allowed: head');
check(R::selectAutoUpdateCommit($authored, $green, $now, 2 * $h, [], [], $c(4))['sha'] === $c(1), 'allowlist off: head');
$pick = R::selectAutoUpdateCommit($authored, $green, $now, 2 * $h, [], ['martindob'], str_repeat('9', 40));
check($pick['sha'] === $c(1) && $pick['range_check'], 'last deployed commit not in the listed history: caller checks the range');
check(R::selectAutoUpdateCommit($authored, $green, $now, 2 * $h, [], ['martindob'])['sha'] === $c(1), 'first run (nothing deployed yet): only the commit itself');
check(R::selectAutoUpdateCommit($authored, $green, $now, 2 * $h, [], ['martindob'], $c(1))['sha'] === $c(1), 'last deployed commit itself: nothing new to check');

echo (Result::$failures === 0 ? 'OK' : 'FAILED').' ('.Result::$checks.' checks, '.Result::$failures." failed)\n";
exit(Result::$failures === 0 ? 0 : 1);
