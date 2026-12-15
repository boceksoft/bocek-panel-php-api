<?php

declare(strict_types=1);

namespace App\Core;

/*
 * GitHub'daki repodan doğrudan .zip arşivi indirip mevcut kurulumun üzerine
 * yazan, git binary'sine / shell_exec'e ihtiyaç duymayan güncelleyici.
 * Paylaşımlı hosting'de (git yok, exec kapalı) çalışacak şekilde tasarlandı.
 *
 * Akış: branch -> son commit SHA (GitHub API) -> .zip indir -> aç ->
 *       yedekle -> backend-api/ üzerine kopyala (asla silme, sadece üstüne yaz) ->
 *       durumu kaydet.
 *
 * NOT: config/app.local.php arşivde asla bulunmaz (git'e girmediği için),
 * bu yüzden kopyalama sırasında kendiliğinden dokunulmadan kalır.
 */
final class Updater
{
    /** @var string backend-api kök dizini */
    private $root;

    /** @var array app config (github_owner, github_repo, github_branch, github_token, github_ca_bundle) */
    private $config;

    /** @var string Son httpGet çağrısındaki bağlantı hatası (cURL errno + mesaj); yoksa boş. */
    private $lastHttpError = '';

    public function __construct(string $backendRoot, array $config)
    {
        $this->root = rtrim($backendRoot, '/');
        $this->config = $config;
    }

    /**
     * Güncellemeyi çalıştırır.
     *
     * @param bool        $force           true ise SHA aynı olsa bile indirip yeniden kurar.
     * @param string|null $requestedVersion Belirli bir git tag (örn. "1.4.0"). null ise: EN SON tag.
     *                                      Repoda hiç tag yoksa branch'in son commit'ine düşer.
     * @return array{updated:bool,from_version:?string,to_version:?string,from_sha:?string,to_sha:string,backup:?string}
     */
    public function run(bool $force = false, $requestedVersion = null): array
    {
        $this->extendExecutionTime();

        $owner  = $this->config['github_owner'] ?? '';
        $repo   = $this->config['github_repo'] ?? '';
        $branch = $this->config['github_branch'] ?? 'main';
        $token  = $this->config['github_token'] ?? '';

        if ($owner === '' || $repo === '') {
            throw new HttpException('github_owner / github_repo tanımlı değil.', 'UPDATE_CONFIG', 500);
        }

        // İndirme/GitHub isteğinden ÖNCE kontrol et: backend-api/ klasörünün
        // kendisine yazılamıyorsa (IIS AppPool izni yoksa) devam etmenin anlamı yok.
        $this->assertRootWritable();

        [$sha, $version] = $this->resolveTarget($owner, $repo, $branch, $token, $requestedVersion);

        $previousState = $this->readState();
        $previousSha = $previousState['sha'] ?? null;
        $previousVersion = $previousState['version'] ?? null;

        if (!$force && $sha === $previousSha) {
            return [
                'updated'      => false,
                'from_version' => $previousVersion,
                'to_version'   => $version,
                'from_sha'     => $previousSha,
                'to_sha'       => $sha,
                'changelog'    => $this->fetchRecentCommits($owner, $repo, $token, $sha, 10),
                'backup'       => null,
            ];
        }   

        // Ne değişti? previousSha -> sha arasındaki commit özetleri (GitHub compare API).
        // Bilgilendirme amaçlıdır; alınamazsa güncellemeyi engellemez.
        $changelog = $this->fetchChangelog($owner, $repo, $token, $previousSha, $sha);

        $tmpZip = $this->downloadZip($owner, $repo, $sha, $token);
        $extractDir = $this->extractZip($tmpZip);
        @unlink($tmpZip);

        try {
            $this->log("FIND SOURCE START {$extractDir}");
            $sourceRoot = $this->findBackendApiRoot($extractDir, $repo, $sha);
            $this->log("FIND SOURCE OK {$sourceRoot}");

            $this->extendExecutionTime();
            $this->log('BACKUP START');
            try {
                $backupPath = $this->backupCurrent();
            } catch (\Throwable $e) {
                $backupPath = null;
                $this->log('BACKUP FAIL ' . get_class($e) . ': ' . $e->getMessage() . ' -- update continues without backup');
            }
            $this->log('BACKUP OK ' . ($backupPath ?? 'none'));

            try {
                $this->log("COPY START {$sourceRoot} -> {$this->root}");
                $this->extendExecutionTime();
                $this->copyOverlay($sourceRoot, $this->root);
                $this->log("COPY OK {$sourceRoot} -> {$this->root}");
            } catch (\Throwable $e) {
                $this->log('COPY FAIL ' . get_class($e) . ': ' . $e->getMessage());

                throw new HttpException(
                    'Guncelleme kopyalama asamasinda basarisiz oldu: ' . $e->getMessage(),
                    'UPDATE_COPY',
                    500,
                    $e
                );
            }

            $this->extendExecutionTime();
            $this->log('STATE WRITE START');
            $this->writeState($sha, $version, $previousSha, $previousVersion, $changelog);
            $this->log('STATE WRITE OK');
            $this->log("OK  {$previousVersion}({$previousSha}) -> {$version}({$sha})");
        } catch (\Throwable $e) {
            $this->log('INSTALL FAIL ' . get_class($e) . ': ' . $e->getMessage());

            throw new HttpException(
                'Guncelleme kurulum asamasinda basarisiz oldu: ' . $e->getMessage(),
                $e instanceof HttpException ? $e->errorCode() : 'UPDATE_INSTALL',
                $e instanceof HttpException ? $e->httpStatus() : 500,
                $e
            );
        } finally {
            try {
                $this->log("CLEANUP START {$extractDir}");
                $this->extendExecutionTime();
                $this->removeDir($extractDir);
                $this->log("CLEANUP OK {$extractDir}");
            } catch (\Throwable $e) {
                $this->log('CLEANUP FAIL ' . get_class($e) . ': ' . $e->getMessage());
            }
        }

        $this->log('RETURN SUCCESS RESPONSE');

        return [
            'updated'      => $previousSha !== $sha,
            'from_version' => $previousVersion,
            'to_version'   => $version,
            'from_sha'     => $previousSha,
            'to_sha'       => $sha,
            'changelog'    => $changelog,
            'backup'       => $backupPath ?? null,
        ];
    }

    /**
     * Kurulum YAPMADAN, iki sürüm/commit arasındaki değişiklik özetini döner.
     * $to boşsa: en son tag (repoda tag yoksa branch HEAD). $from boşsa: şu an
     * sunucuda kurulu olan sürüm. Böylece bir sürümü kurmadan önce "neler
     * değişecek" görülebilir.
     *
     * @param string|null $from Tag adı ya da commit sha. Boşsa: kurulu sürüm.
     * @param string|null $to   Tag adı ya da commit sha. Boşsa: en son tag.
     * @return array{from_version:?string,from_sha:?string,to_version:?string,to_sha:string,changelog:array<int,array{sha:string,message:string}>}
     */
    public function previewChangelog($from = null, $to = null): array
    {
        $owner  = $this->config['github_owner'] ?? '';
        $repo   = $this->config['github_repo'] ?? '';
        $branch = $this->config['github_branch'] ?? 'main';
        $token  = $this->config['github_token'] ?? '';

        if ($owner === '' || $repo === '') {
            throw new HttpException('github_owner / github_repo tanımlı değil.', 'UPDATE_CONFIG', 500);
        }

        $tags = $this->fetchTags($owner, $repo, $token);

        if ($to !== null && $to !== '') {
            $toTag = $this->findTag($tags, $to);
            if ($toTag === null) {
                throw new HttpException("İstenen versiyon bulunamadı: {$to}", 'UPDATE_VERSION_NOT_FOUND', 404);
            }
            $toSha = $toTag['sha'];
            $toVersion = $toTag['name'];
        } else {
            $latest = $this->pickLatestTag($tags);
            if ($latest !== null) {
                $toSha = $latest['sha'];
                $toVersion = $latest['name'];
            } else {
                $toSha = $this->resolveBranchSha($owner, $repo, $branch, $token);
                $toVersion = null;
            }
        }

        if ($from !== null && $from !== '') {
            $fromTag = $this->findTag($tags, $from);
            if ($fromTag === null) {
                throw new HttpException("İstenen versiyon bulunamadı: {$from}", 'UPDATE_VERSION_NOT_FOUND', 404);
            }
            $fromSha = $fromTag['sha'];
            $fromVersion = $fromTag['name'];
        } else {
            $current = $this->readState();
            $fromSha = $current['sha'] ?? null;
            $fromVersion = $current['version'] ?? null;
        }

        return [
            'from_version' => $fromVersion,
            'from_sha'     => $fromSha,
            'to_version'   => $toVersion,
            'to_sha'       => $toSha,
            'changelog'    => $this->fetchChangelog($owner, $repo, $token, $fromSha, $toSha),
        ];
    }

    /**
     * base..head arasındaki commit'lerin özetini (GitHub compare API) döner;
     * en yeni commit ilk sırada. base null/head ile aynıysa boş liste (karşılaştıracak
     * bir şey yok — ör. ilk kurulum). En fazla 50 commit gösterilir.
     *
     * @param string|null $base
     * @return array<int,array{sha:string,message:string}>
     */
    private function fetchChangelog(string $owner, string $repo, string $token, $base, string $head): array
    {
        if ($base === null) {
            return $this->fetchRecentCommits($owner, $repo, $token, $head, 10);
        }

        if ($base === $head) {
            return [];
        }

        $url = "https://api.github.com/repos/{$owner}/{$repo}/compare/{$base}...{$head}";
        [$status, $body] = $this->httpGet($url, $this->githubHeaders($token, 'application/vnd.github+json'));

        if ($status !== 200) {
            $this->log("UYARI: changelog alınamadı (HTTP {$status}) {$base}...{$head}");

            return [];
        }

        $data = json_decode($body, true);
        if (!is_array($data) || empty($data['commits']) || !is_array($data['commits'])) {
            return [];
        }

        $commits = [];
        foreach (array_reverse($data['commits']) as $commit) {
            $message = (string) ($commit['commit']['message'] ?? '');
            $firstLine = trim(explode("\n", $message)[0]);
            if ($firstLine === '') {
                continue;
            }

            $commits[] = [
                'sha'     => substr((string) ($commit['sha'] ?? ''), 0, 7),
                'message' => $firstLine,
            ];

            if (count($commits) >= 50) {
                break;
            }
        }

        return $commits;
    }

    /**
     * @return array<int,array{sha:string,message:string}>
     */
    private function fetchRecentCommits(string $owner, string $repo, string $token, string $sha, int $limit): array
    {
        $url = "https://api.github.com/repos/{$owner}/{$repo}/commits?sha={$sha}&per_page={$limit}";
        [$status, $body] = $this->httpGet($url, $this->githubHeaders($token, 'application/vnd.github+json'));

        if ($status !== 200) {
            $this->log("UYARI: son commitler alinamadi (HTTP {$status}) {$sha}");

            return [];
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            return [];
        }

        $commits = [];
        foreach ($data as $commit) {
            $message = (string) ($commit['commit']['message'] ?? '');
            $firstLine = trim(explode("\n", $message)[0]);
            if ($firstLine === '') {
                continue;
            }

            $commits[] = [
                'sha'     => substr((string) ($commit['sha'] ?? ''), 0, 7),
                'message' => $firstLine,
            ];

            if (count($commits) >= $limit) {
                break;
            }
        }

        return $commits;
    }

    /**
     * Kurulacak hedefi belirler:
     *  - $requestedVersion verildiyse: o tag'i bul (yoksa hata).
     *  - Verilmediyse: repodaki en son (semver en büyük) tag.
     *  - Repoda hiç tag yoksa: branch'in son commit'i (version = null).
     *
     * @param string|null $requestedVersion
     * @return array{0:string,1:?string} [sha, version]
     */
    private function resolveTarget(string $owner, string $repo, string $branch, string $token, $requestedVersion): array
    {
        $tags = $this->fetchTags($owner, $repo, $token);

        if ($requestedVersion !== null && $requestedVersion !== '') {
            $tag = $this->findTag($tags, $requestedVersion);
            if ($tag === null) {
                throw new HttpException(
                    "İstenen versiyon bulunamadı: {$requestedVersion}",
                    'UPDATE_VERSION_NOT_FOUND',
                    404
                );
            }

            return [$tag['sha'], $tag['name']];
        }

        $latest = $this->pickLatestTag($tags);
        if ($latest !== null) {
            return [$latest['sha'], $latest['name']];
        }

        // Repoda hiç tag yok: branch'in son commit'ine düş (henüz tag atılmamış proje).
        return [$this->resolveBranchSha($owner, $repo, $branch, $token), null];
    }

    /**
     * backend-api/ klasörünün gerçekten yazılabilir olduğunu, bir dosya
     * yazıp silerek doğrular (is_writable() IIS/impersonation altında
     * yanıltıcı olabilir; gerçek bir yazma denemesi daha güvenilir).
     */
    private function assertRootWritable(): void
    {
        $probe = $this->root . '/.write-test-' . bin2hex(random_bytes(4));

        error_clear_last();
        $ok = @file_put_contents($probe, 'ok') !== false;
        if ($ok) {
            @unlink($probe);

            return;
        }

        $lastError = error_get_last();
        throw new HttpException(
            'backend-api klasörüne yazma izni yok: ' . $this->root
                . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')'
                . ' — IIS Application Pool kimliğine bu klasörde "Modify" izni ver.',
            'UPDATE_NOT_WRITABLE',
            500
        );
    }

    /**
     * Şu an sunucuda kayıtlı olan (son başarılı güncellemenin) commit SHA'sı.
     *
     * @return string|null
     */
    public function deployedSha()
    {
        $state = $this->readState();

        return $state['sha'] ?? null;
    }

    /**
     * Şu an sunucuda kayıtlı olan sürüm (git tag). Repo hiç tag'lenmediyse null.
     *
     * @return string|null
     */
    public function deployedVersion()
    {
        $state = $this->readState();

        return $state['version'] ?? null;
    }

    /**
     * @return array{sha:?string, version:?string, deployed_at:?string, previous_sha:?string, previous_version:?string, changelog:array}
     */
    public function readState(): array
    {
        $empty = [
            'sha' => null, 'version' => null, 'deployed_at' => null,
            'previous_sha' => null, 'previous_version' => null, 'changelog' => [],
        ];

        $path = $this->stateFile();
        if (!is_file($path)) {
            return $empty;
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? array_merge($empty, $data) : $empty;
    }

    /**
     * Repodaki tüm tag'leri (isim + commit sha) döner. Tag yoksa boş dizi.
     *
     * @return array<int,array{name:string,sha:string}>
     */
    private function fetchTags(string $owner, string $repo, string $token): array
    {
        $url = "https://api.github.com/repos/{$owner}/{$repo}/tags?per_page=100";
        [$status, $body] = $this->httpGet($url, $this->githubHeaders($token, 'application/vnd.github+json'));

        if ($status !== 200) {
            throw new HttpException(
                "GitHub'dan etiket (tag) listesi alınamadı (HTTP {$status})" . $this->httpErrorSuffix($status, $body) . ".",
                'UPDATE_GITHUB',
                502
            );
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            return [];
        }

        $tags = [];
        foreach ($data as $row) {
            if (!empty($row['name']) && !empty($row['commit']['sha'])) {
                $tags[] = ['name' => (string) $row['name'], 'sha' => (string) $row['commit']['sha']];
            }
        }

        return $tags;
    }

    /**
     * Semver benzeri (1.2.3, v1.2.3, 1.2, 1 gibi) tag'ler arasından en büyüğünü seçer.
     * Semver'e uymayan tag'ler (örn. "nightly") sıralamaya katılmaz.
     *
     * @param array<int,array{name:string,sha:string}> $tags
     * @return array{name:string,sha:string}|null
     */
    private function pickLatestTag(array $tags)
    {
        $best = null;
        $bestVersion = null;

        foreach ($tags as $tag) {
            $normalized = ltrim($tag['name'], 'vV');
            if (preg_match('/^\d+(\.\d+){0,2}/', $normalized) !== 1) {
                continue;
            }

            if ($bestVersion === null || version_compare($normalized, $bestVersion, '>')) {
                $bestVersion = $normalized;
                $best = $tag;
            }
        }

        return $best;
    }

    /**
     * İstenen tag adını arar. "1.4.0" <-> "v1.4.0" farkını tolere eder.
     *
     * @param array<int,array{name:string,sha:string}> $tags
     * @return array{name:string,sha:string}|null
     */
    private function findTag(array $tags, string $wanted)
    {
        $wanted = trim($wanted);

        foreach ($tags as $tag) {
            if ($tag['name'] === $wanted) {
                return $tag;
            }
        }

        $alt = (strncasecmp($wanted, 'v', 1) === 0) ? substr($wanted, 1) : ('v' . $wanted);
        foreach ($tags as $tag) {
            if ($tag['name'] === $alt) {
                return $tag;
            }
        }

        return null;
    }

    private function resolveBranchSha(string $owner, string $repo, string $branch, string $token): string
    {
        $url = "https://api.github.com/repos/{$owner}/{$repo}/commits/{$branch}";
        [$status, $body] = $this->httpGet($url, $this->githubHeaders($token, 'application/vnd.github+json'));

        if ($status !== 200) {
            throw new HttpException(
                "GitHub'dan son commit alınamadı (HTTP {$status})" . $this->httpErrorSuffix($status, $body) . ".",
                'UPDATE_GITHUB',
                502
            );
        }

        $data = json_decode($body, true);
        if (!is_array($data) || empty($data['sha'])) {
            throw new HttpException('GitHub yanıtında SHA bulunamadı.', 'UPDATE_GITHUB', 502);
        }

        return (string) $data['sha'];
    }

    private function downloadZip(string $owner, string $repo, string $sha, string $token): string
    {
        $url = "https://api.github.com/repos/{$owner}/{$repo}/zipball/{$sha}";
        [$status, $body] = $this->httpGet($url, $this->githubHeaders($token, 'application/vnd.github+json'), true);

        if ($status !== 200 || $body === '') {
            throw new HttpException(
                "GitHub arşivi indirilemedi (HTTP {$status})" . $this->httpErrorSuffix($status, $body) . ".",
                'UPDATE_DOWNLOAD',
                502
            );
        }

        $tmpPath = $this->tmpDir() . '/ghzip_' . bin2hex(random_bytes(6)) . '.zip';

        error_clear_last();
        $written = @file_put_contents($tmpPath, $body);

        if ($written === false) {
            $lastError = error_get_last();
            throw new HttpException(
                'Geçici zip dosyası yazılamadı: ' . $tmpPath
                    . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')'
                    . ' — PHP\'nin backend-api klasörüne yazma izni olduğundan emin ol.',
                'UPDATE_TMP',
                500
            );
        }

        return $tmpPath;
    }

    private function extractZip(string $zipPath): string
    {
        if (!class_exists('ZipArchive')) {
            throw new HttpException('PHP zip eklentisi (ZipArchive) kurulu değil.', 'UPDATE_ZIP_EXT', 500);
        }

        $zip = new \ZipArchive();
        $openResult = $zip->open($zipPath);
        if ($openResult !== true) {
            throw new HttpException(
                "Zip arşivi açılamadı (kod: {$openResult}): {$zipPath}",
                'UPDATE_ZIP_OPEN',
                500
            );
        }

        $extractDir = $this->tmpDir() . '/ghextract_' . bin2hex(random_bytes(6));
        if (!@mkdir($extractDir, 0755, true) && !is_dir($extractDir)) {
            $lastError = error_get_last();
            throw new HttpException(
                'Geçici çıkarma klasörü oluşturulamadı: ' . $extractDir
                    . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')',
                'UPDATE_TMP',
                500
            );
        }

        if (!$zip->extractTo($extractDir)) {
            $zip->close();
            throw new HttpException('Zip arşivi açılamadı (extractTo başarısız).', 'UPDATE_ZIP_EXTRACT', 500);
        }
        $zip->close();

        return $extractDir;
    }

    /**
     * Geçici dosyalar için çalışma klasörü. sys_get_temp_dir() yerine site
     * yapısına göre config'ten gelen (git_temp_dir) YAZILABİLİR bir klasör
     * kullanılır — genelde uploads/ altı, çünkü site zaten oraya yazıp CDN'e
     * servis ediyor. Her sitede yol farklı olabileceği için değer
     * config/app.php'den (varsayılan) veya config/app.local.php'den
     * (site-özel override) gelir; IIS/paylaşımlı hosting'deki izin
     * belirsizliklerinden (sistem temp veya backend-api'nin kendi izinleri)
     * bu sayede etkilenmez.
     */
    private function tmpDir(): string
    {
        $dir = $this->config['git_temp_dir'] ?? (dirname($this->root) . '/uploads/git-temp');

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $lastError = error_get_last();
            throw new HttpException(
                'Geçici klasör oluşturulamadı: ' . $dir
                    . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')'
                    . ' — PHP\'nin uploads/ klasörüne yazma izni olduğundan emin ol.',
                'UPDATE_TMP',
                500
            );
        }

        return $dir;
    }

    /**
     * GitHub arşivi "{repo}-{kısa-sha}/" adlı tek bir kök klasörle gelir.
     * Deploy edeceğimiz gerçek içerik onun altındaki backend-api/ klasörüdür.
     */
    private function findBackendApiRoot(string $extractDir, string $repo, string $sha): string
    {
        error_clear_last();
        $scannedEntries = @scandir($extractDir);
        if ($scannedEntries === false) {
            $lastError = error_get_last();
            throw new HttpException(
                'Arsiv cikarma klasoru okunamadi: ' . $extractDir
                    . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')',
                'UPDATE_ZIP_LAYOUT',
                500
            );
        }

        $entries = array_values(array_diff($scannedEntries, ['.', '..']));
        $rootFolder = null;

        foreach ($entries as $entry) {
            if (is_dir($extractDir . '/' . $entry)) {
                $rootFolder = $entry;
                break;
            }
        }

        if ($rootFolder === null) {
            throw new HttpException('Arşiv içeriği beklenen formatta değil.', 'UPDATE_ZIP_LAYOUT', 500);
        }

        $backendApiPath = $extractDir . '/' . $rootFolder . '/backend-api';
        if (!is_dir($backendApiPath)) {
            throw new HttpException('Arşivde backend-api klasörü bulunamadı.', 'UPDATE_ZIP_LAYOUT', 500);
        }

        return $backendApiPath;
    }

    /**
     * Mevcut backend-api klasörünü .backups/{timestamp}.zip olarak yedekler,
     * en son 3 yedeği tutar.
     *
     * @return string|null
     */
    private function backupCurrent()
    {
        if (empty($this->config['update_backup_enabled'])) {
            $this->log('BACKUP SKIP update_backup_enabled=false');

            return null;
        }

        if (!class_exists('ZipArchive')) {
            return null;
        }

        $backupDir = $this->root . '/.backups';
        if (!is_dir($backupDir)) {
            mkdir($backupDir, 0755, true);
        }

        $backupPath = $backupDir . '/' . date('Ymd-His') . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($backupPath, \ZipArchive::CREATE) !== true) {
            $this->log('UYARI: yedek alınamadı (' . $backupPath . '), güncelleme yedeksiz devam etti.');

            return null;
        }

        $this->addDirToZip($zip, $this->root, '', $this->backupExcludePaths($backupDir));
        $zip->close();

        $this->pruneBackups($backupDir, 3);

        return $backupPath;
    }

    /**
     * @param array<int,string> $excludedPaths
     */
    private function addDirToZip(\ZipArchive $zip, string $dir, string $prefix, array $excludedPaths = []): void
    {
        $this->extendExecutionTime();

        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $fullPath = $dir . '/' . $entry;
            if ($this->isBackupExcludedPath($fullPath, $excludedPaths)) {
                continue;
            }

            $zipPath = $prefix === '' ? $entry : $prefix . '/' . $entry;

            if (is_dir($fullPath)) {
                $this->addDirToZip($zip, $fullPath, $zipPath, $excludedPaths);
            } else {
                $zip->addFile($fullPath, $zipPath);
            }
        }
    }

    /**
     * @return array<int,string>
     */
    private function backupExcludePaths(string $backupDir): array
    {
        $paths = [
            $backupDir,
            $this->tmpDir(),
            $this->root . '/.update.log',
            $this->root . '/.deploy-state.json',
        ];

        $normalized = [];
        foreach ($paths as $path) {
            $real = realpath($path);
            $normalized[] = $this->normalizePath($real !== false ? $real : $path);
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param array<int,string> $excludedPaths
     */
    private function isBackupExcludedPath(string $path, array $excludedPaths): bool
    {
        $real = realpath($path);
        $path = $this->normalizePath($real !== false ? $real : $path);

        foreach ($excludedPaths as $excludedPath) {
            if ($path === $excludedPath || strpos($path, $excludedPath . '/') === 0) {
                return true;
            }
        }

        return false;
    }

    private function normalizePath(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    private function pruneBackups(string $backupDir, int $keep): void
    {
        $files = glob($backupDir . '/*.zip') ?: [];
        sort($files);
        $excess = count($files) - $keep;
        for ($i = 0; $i < $excess; $i++) {
            @unlink($files[$i]);
        }
    }

    /**
     * Kaynaktaki her dosyayı hedefin üzerine kopyalar. HİÇBİR ŞEY SİLMEZ —
     * arşivde olmayan yerel dosyalar (config/app.local.php, .backups, .update.log,
     * .deploy-state.json) olduğu gibi kalır.
     */
    private function copyOverlay(string $source, string $dest): void
    {
        error_clear_last();
        $entries = @scandir($source);
        if ($entries === false) {
            $lastError = error_get_last();
            throw new HttpException(
                'Kaynak klasor okunamadi: ' . $source
                    . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')',
                'UPDATE_COPY',
                500
            );
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $from = $source . '/' . $entry;
            $to = $dest . '/' . $entry;

            if (is_dir($from)) {
                if (!is_dir($to) && !@mkdir($to, 0755, true) && !is_dir($to)) {
                    $lastError = error_get_last();
                    $this->log(
                        'COPY MKDIR FAIL from=' . $from
                        . ' to=' . $to
                        . ' parent=' . dirname($to)
                        . ' parent_writable=' . (is_writable(dirname($to)) ? 'yes' : 'no')
                        . ' error=' . ($lastError['message'] ?? 'unknown')
                    );
                    throw new HttpException(
                        'Klasör oluşturulamadı: ' . $to
                            . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')',
                        'UPDATE_COPY',
                        500
                    );
                }
                $this->copyOverlay($from, $to);
            } else {
                error_clear_last();
                if (!@copy($from, $to)) {
                    $lastError = error_get_last();
                    $this->log(
                        'COPY FILE FAIL from=' . $from
                        . ' to=' . $to
                        . ' from_readable=' . (is_readable($from) ? 'yes' : 'no')
                        . ' parent_writable=' . (is_writable(dirname($to)) ? 'yes' : 'no')
                        . ' target_exists=' . (file_exists($to) ? 'yes' : 'no')
                        . ' target_writable=' . (file_exists($to) && is_writable($to) ? 'yes' : 'no')
                        . ' source_size=' . (is_file($from) ? (string) filesize($from) : 'n/a')
                        . ' error=' . ($lastError['message'] ?? 'unknown')
                    );
                    throw new HttpException(
                        'Dosya kopyalanamadı: ' . $to
                            . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')',
                        'UPDATE_COPY',
                        500
                    );
                }
            }
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        error_clear_last();
        $entries = @scandir($dir);
        if ($entries === false) {
            $lastError = error_get_last();
            throw new HttpException(
                'Silinecek klasor okunamadi: ' . $dir
                    . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')',
                'UPDATE_CLEANUP',
                500
            );
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                error_clear_last();
                if (!@unlink($path) && file_exists($path)) {
                    $lastError = error_get_last();
                    $this->log(
                        'CLEANUP FILE FAIL path=' . $path
                        . ' writable=' . (is_writable($path) ? 'yes' : 'no')
                        . ' parent_writable=' . (is_writable(dirname($path)) ? 'yes' : 'no')
                        . ' error=' . ($lastError['message'] ?? 'unknown')
                    );
                    throw new HttpException(
                        'Gecici dosya silinemedi: ' . $path
                            . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')',
                        'UPDATE_CLEANUP',
                        500
                    );
                }
            }
        }

        error_clear_last();
        if (!@rmdir($dir) && is_dir($dir)) {
            $lastError = error_get_last();
            $this->log(
                'CLEANUP DIR FAIL path=' . $dir
                . ' writable=' . (is_writable($dir) ? 'yes' : 'no')
                . ' parent_writable=' . (is_writable(dirname($dir)) ? 'yes' : 'no')
                . ' error=' . ($lastError['message'] ?? 'unknown')
            );
            throw new HttpException(
                'Gecici klasor silinemedi: ' . $dir
                    . ' (' . ($lastError['message'] ?? 'bilinmeyen hata') . ')',
                'UPDATE_CLEANUP',
                500
            );
        }
    }

    /**
     * @param string|null $version
     * @param string|null $previousSha
     * @param string|null $previousVersion
     * @param array<int,array{sha:string,message:string}> $changelog
     */
    private function writeState(string $sha, $version, $previousSha, $previousVersion, array $changelog = []): void
    {
        $state = [
            'sha'              => $sha,
            'version'          => $version,
            'previous_sha'     => $previousSha,
            'previous_version' => $previousVersion,
            'changelog'        => $changelog,
            'deployed_at'      => date('Y-m-d H:i:s'),
        ];
        file_put_contents($this->stateFile(), json_encode($state, JSON_PRETTY_PRINT));
    }

    private function stateFile(): string
    {
        return $this->root . '/.deploy-state.json';
    }

    private function log(string $line): void
    {
        $entry = '[' . date('Y-m-d H:i:s') . '] ' . $line . "\n";
        @file_put_contents($this->root . '/.update.log', $entry, FILE_APPEND);
    }

    private function extendExecutionTime(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        @ini_set('max_execution_time', '300');
    }

    /**
     * @return array<int,string>
     */
    private function githubHeaders(string $token, string $accept): array
    {
        $headers = [
            'User-Agent: bocek-panel-updater',
            'Accept: ' . $accept,
        ];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        return $headers;
    }

    /**
     * @param array<int,string> $headers
     * @return array{0:int,1:string}
     */
    private function httpGet(string $url, array $headers, bool $binary = false): array
    {
        $this->extendExecutionTime();
        $this->lastHttpError = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 20);
            curl_setopt($ch, CURLOPT_TIMEOUT, 240);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            // api.github.com yalnızca IPv4 yayınlıyor; IPv6 çözümlemesi bozuk sunucularda takılmayı önler.
            if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
                curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
            }
            $caBundle = $this->caBundlePath();
            if ($caBundle !== null) {
                curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
            }

            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            curl_close($ch);

            if ($body === false || $errno !== 0) {
                $this->lastHttpError = 'cURL #' . $errno . ': ' . ($error !== '' ? $error : 'bilinmeyen hata');
                if ($errno === 60 || $errno === 77) {
                    $this->lastHttpError .= ' — PHP sertifika (CA) paketini bulamıyor: php.ini\'de curl.cainfo ve openssl.cafile'
                        . ' bir cacert.pem dosyasını göstermeli ya da config/app.local.php\'ye \'github_ca_bundle\' => \'C:/.../cacert.pem\' eklenmeli.'
                        . ' (Şu an kullanılan: ' . ($caBundle ?? 'php.ini varsayılanı') . ')';
                }
                $this->log('httpGet HATA ' . $this->redactUrl($url) . ' -> HTTP ' . $status . ', ' . $this->lastHttpError);
            } elseif ($status !== 200) {
                $this->log('httpGet ' . $this->redactUrl($url) . ' -> HTTP ' . $status . ' ' . substr((string) $body, 0, 300));
            }

            return [$status, $body === false ? '' : $body];
        }

        // curl yoksa: stream context ile dene (basit tek yönlendirme takibi).
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        $caBundle = $this->caBundlePath();
        if ($caBundle !== null) {
            $ssl['cafile'] = $caBundle;
        }
        $context = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'header'        => implode("\r\n", $headers),
                'timeout'       => 240,
                'follow_location' => 1,
                'max_redirects' => 5,
                'ignore_errors' => true,
            ],
            'ssl' => $ssl,
        ]);

        error_clear_last();
        $body = @file_get_contents($url, false, $context);
        $status = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            // Yönlendirme varsa son durum satırını al.
            foreach ($http_response_header as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $status = (int) $m[1];
                }
            }
        }

        if ($body === false) {
            $lastError = error_get_last();
            $this->lastHttpError = 'file_get_contents (cURL eklentisi yok): ' . ($lastError['message'] ?? 'bilinmeyen hata');
            $this->log('httpGet HATA ' . $this->redactUrl($url) . ' -> HTTP ' . $status . ', ' . $this->lastHttpError);
        } elseif ($status !== 200) {
            $this->log('httpGet ' . $this->redactUrl($url) . ' -> HTTP ' . $status . ' ' . substr((string) $body, 0, 300));
        }

        return [$status, $body === false ? '' : $body];
    }

    /**
     * Kullanılacak CA paketi: önce config 'github_ca_bundle', php.ini'de curl.cainfo/openssl.cafile
     * tanımlı değilse bilinen yaygın konumlar. Bulunamazsa null (PHP/cURL varsayılanı kullanılır).
     */
    private function caBundlePath()
    {
        $configured = (string) ($this->config['github_ca_bundle'] ?? '');
        if ($configured !== '') {
            return is_readable($configured) ? $configured : null;
        }

        if ((string) ini_get('curl.cainfo') !== '' || (string) ini_get('openssl.cafile') !== '') {
            return null;
        }

        $candidates = [
            $this->root . '/config/cacert.pem',
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
        ];
        $phpDir = defined('PHP_BINARY') ? dirname((string) PHP_BINARY) : '';
        if ($phpDir !== '') {
            $candidates[] = $phpDir . '/extras/ssl/cacert.pem';
            $candidates[] = $phpDir . '/cacert.pem';
        }

        foreach ($candidates as $path) {
            if (@is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Hata mesajına eklenecek ayrıntı: bağlantı hatası ya da GitHub'ın kendi mesajı.
     */
    private function httpErrorSuffix(int $status, string $body): string
    {
        if ($this->lastHttpError !== '') {
            return ' — ' . $this->lastHttpError;
        }

        $data = json_decode($body, true);
        if (is_array($data) && !empty($data['message'])) {
            $hint = '';
            if ($status === 401) {
                $hint = ' (github_token geçersiz ya da süresi dolmuş)';
            } elseif ($status === 404) {
                $hint = ' (repo özel ise github_token eksik ya da repoya erişimi yok)';
            } elseif ($status === 403) {
                $hint = ' (rate limit ya da token yetkisi yetersiz)';
            }

            return ' — GitHub: ' . (string) $data['message'] . $hint;
        }

        return '';
    }

    private function redactUrl(string $url): string
    {
        return (string) preg_replace('#\?.*$#', '', $url);
    }
}
