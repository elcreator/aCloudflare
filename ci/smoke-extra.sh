# Plugin-specific smoke assertions for aCloudflare. Sourced by ci/smoke.sh (after
# the migrations check) with $evo_dir, $here, step() and fail() already defined.
# This is the one place, besides plugin.env, that differs between plugins.

step "aCloudflare tables and permissions exist"
php -r '
$evo = $argv[1];
$dbs = array_merge(glob($evo . "/core/database/*.sqlite") ?: [], glob($evo . "/database/*.sqlite") ?: []);
if (!$dbs) { fwrite(STDERR, "no sqlite database\n"); exit(1); }
$pdo = new PDO("sqlite:" . $dbs[0], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = \"table\"")->fetchAll(PDO::FETCH_COLUMN);
$bad = 0;
foreach (["acf_purge_jobs", "acf_ip_actions", "acf_state", "acf_redirects"] as $want) {
    $hit = array_filter($tables, fn($t) => substr($t, -strlen($want)) === $want);
    printf("%s table %s\n", $hit ? "ok  " : "MISS", $want);
    $bad += $hit ? 0 : 1;
}
$prefix = "";
foreach ($tables as $t) { if (substr($t, -14) === "acf_purge_jobs") { $prefix = substr($t, 0, -14); } }
$perm = $prefix . "permissions";
if (!in_array($perm, $tables, true)) { fwrite(STDERR, "no permissions table\n"); exit(1); }
$keys = $pdo->query("SELECT \"key\" FROM \"" . $perm . "\"")->fetchAll(PDO::FETCH_COLUMN);
foreach (["acloudflare", "acloudflare_manage"] as $want) {
    printf("%s permission %s\n", in_array($want, $keys, true) ? "ok  " : "MISS", $want);
    $bad += in_array($want, $keys, true) ? 0 : 1;
}
exit($bad ? 1 : 0);
' "$evo_dir" || fail "aCloudflare tables or permissions are missing"

step "cloudflare:* commands are registered"
for name in cloudflare:status cloudflare:purge cloudflare:doctor cloudflare:rules cloudflare:demo; do
    ( cd "$evo_dir" && php core/artisan list --raw 2>/dev/null | grep -q "^$name " ) || fail "artisan command $name is not registered"
    echo "ok   $name"
done

step "cloudflare:status"
( cd "$evo_dir" && php core/artisan cloudflare:status ) || fail "php core/artisan cloudflare:status exited non-zero"
