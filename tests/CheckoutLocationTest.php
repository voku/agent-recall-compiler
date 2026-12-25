<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\AnalysisFingerprint;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\LocalBindingEntry;
use voku\AgentRecallCompiler\CompileRequest;
use voku\AgentRecallCompiler\CompileResult;
use voku\AgentRecallCompiler\RecallCompiler;
use voku\AgentRecallCompiler\RecallRootConfig;

/** @internal */
final class CheckoutLocationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . '/agent-recall-location-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            self::assertInstanceOf(SplFileInfo::class, $entry);
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testTheSameRepositoryGivesTheSameArtifactsInEveryDirectory(): void
    {
        $first = $this->compile($this->root . '/first');
        $second = $this->compile($this->root . '/some/deeper/second');

        self::assertSame($first->bundleSha256, $second->bundleSha256);
        foreach (['recall.bundle.json', 'facts.json', 'selection-report.json', 'system.md', 'system.reviewer.md', 'validation-plan.md', 'meta.json'] as $artifact) {
            self::assertFileEquals($first->outputDirectory . '/' . $artifact, $second->outputDirectory . '/' . $artifact);
            self::assertStringNotContainsString($this->root, (string) file_get_contents($first->outputDirectory . '/' . $artifact), $artifact);
        }
    }

    public function testSourcesAreNamedRelativeToTheProjectRoot(): void
    {
        $result = $this->compile($this->root . '/first');

        /** @var array{facts: list<array{id: string, source_ref: string}>, task: array{source_path: string}, snapshot: array{providers: list<array{manifest: array{id: string, source_paths: list<string>}}>}} $bundle */
        $bundle = json_decode((string) file_get_contents($result->bundlePath()), true, 512, JSON_THROW_ON_ERROR);
        $sources = array_column($bundle['facts'], 'source_ref', 'id');
        self::assertSame('composer.json', $sources['project.capabilities']);
        self::assertSame('.agent-loop/map/php-symbols.json', $sources['map.snapshot']);
        self::assertSame('prompts.json#trace', $sources['operating-prompt.trace']);
        self::assertSame('brief.json', $sources['task.DEMO-1']);
        self::assertSame('brief.json', $bundle['task']['source_path']);

        $providers = array_column(array_column($bundle['snapshot']['providers'], 'manifest'), 'source_paths', 'id');
        self::assertSame(['.agent-loop/map/php-symbols.json', '.'], $providers['agent-map']);
        self::assertSame(['prompts.json'], $providers['operating-prompts']);
    }

    public function testEveryMapFactNamesTheDigestOfTheIndexedMap(): void
    {
        $result = $this->compile($this->root . '/first');

        /** @var array{facts: list<array{id: string, payload: array<string, mixed>}>} $facts */
        $facts = json_decode((string) file_get_contents($result->outputDirectory . '/facts.json'), true, 512, JSON_THROW_ON_ERROR);
        $digests = [];
        foreach ($facts['facts'] as $fact) {
            if (isset($fact['payload']['map_digest'])) {
                $digests[$fact['id']] = $fact['payload']['map_digest'];
            }
        }

        $expected = $this->map($this->root . '/first')->mapDigest();
        self::assertSame(['map.file.src/Greeter.php' => $expected, 'map.snapshot' => $expected], $digests);
    }

    public function testSourceOutsideTheProjectRootKeepsItsPath(): void
    {
        mkdir($this->root . '/project/src', 0o775, true);
        mkdir($this->root . '/project-other', 0o775, true);
        file_put_contents($this->root . '/project/src/a.json', '{}');
        file_put_contents($this->root . '/project-other/a.json', '{}');
        symlink($this->root . '/project', $this->root . '/link');
        $config = new RecallRootConfig($this->root . '/project/.agent-loop/learning', 'constraints/active', $this->root . '/project');

        self::assertSame('src/a.json', $config->projectSourceRef($this->root . '/project/src/a.json'));
        self::assertSame('src/a.json#id', $config->projectSourceRef($this->root . '/project/src/a.json#id'));
        self::assertSame('src/a.json#id', $config->projectSourceRef($this->root . '/link/src/a.json#id'));
        self::assertSame('src/a.json#App\Greeter::greet', $config->projectSourceRef($this->root . '/project/src/a.json#App\Greeter::greet'));
        self::assertSame('src/a.json#App\Greeter::greet', $config->projectSourceRef($this->root . '/link/src/a.json#App\Greeter::greet'));
        self::assertSame('src/a.json#first/../second//third', $config->projectSourceRef($this->root . '/project/src/../src/a.json#first/../second//third'));
        self::assertSame('src/missing.json#first/../second', $config->projectSourceRef($this->root . '/project/src/missing.json#first/../second'));
        self::assertSame('.', $config->projectSourceRef($this->root . '/project'));
        self::assertSame('.', $config->projectSourceRef($this->root . '/project/'));
        self::assertSame($this->root . '/project-other/a.json', $config->projectSourceRef($this->root . '/project-other/a.json'));
        self::assertSame('agent-learning:note.1', $config->projectSourceRef('agent-learning:note.1'));
        self::assertSame('inline', $config->projectSourceRef('inline'));
        self::assertSame('\App\Greeter', $config->projectSourceRef('\App\Greeter'));
        self::assertSame('{"a":"b"}', $config->resolveArgument('{"a":"b"}'));

        $parentOfWorkingDirectory = new RecallRootConfig($this->root, 'constraints/active', dirname((string) getcwd()));
        self::assertFileExists('composer.json');
        self::assertSame('composer.json', $parentOfWorkingDirectory->projectSourceRef('composer.json'));

        $withoutProject = new RecallRootConfig($this->root, 'constraints/active');
        self::assertSame($this->root . '/project/src/a.json', $withoutProject->projectSourceRef($this->root . '/project/src/a.json'));
    }

    public function testDirectoryWithAHashSignIsNotTakenForAFragment(): void
    {
        mkdir($this->root . '/c#/project', 0o775, true);
        file_put_contents($this->root . '/c#/project/a.json', '{}');
        symlink($this->root . '/c#', $this->root . '/link#');
        $config = new RecallRootConfig($this->root . '/c#/project', 'constraints/active', $this->root . '/c#/project');

        self::assertSame('a.json', $config->projectSourceRef($this->root . '/c#/project/a.json'));
        self::assertSame('missing.json#a/../b', $config->projectSourceRef($this->root . '/c#/project/missing.json#a/../b'));
        self::assertSame('a.json#App\Greeter', $config->projectSourceRef($this->root . '/c#/project/a.json#App\Greeter'));
        self::assertSame('a.json', $config->projectSourceRef($this->root . '/link#/project/a.json'));
        self::assertSame('a.json#App\Greeter', $config->projectSourceRef($this->root . '/link#/project/a.json#App\Greeter'));
    }

    public function testArgumentsMayBeRelativeToAnyDirectory(): void
    {
        $project = $this->root . '/first';
        $this->compile($project);
        // Another brief.json at the project root must not be named as the source.
        rename($project . '/brief.json', $project . '/docs/brief.json');
        file_put_contents($project . '/brief.json', '{}');
        $fromRoot = $this->compileFrom($project, './docs/brief.json', '', '.');

        foreach (['docs/../docs/brief.json' => [$project, '', '.'], 'brief.json' => [$project . '/docs', '../', '..']] as $brief => [$directory, $prefix, $mapRoot]) {
            self::assertSame($fromRoot, $this->compileFrom($directory, $brief, $prefix, $mapRoot), $directory);
        }
        /** @var array{task: array{source_path: string}} $bundle */
        $bundle = json_decode((string) file_get_contents($project . '/out/recall.bundle.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('docs/brief.json', $bundle['task']['source_path']);
    }

    public function testMissingSearchIndexIsNamedRelativeToTheProjectRoot(): void
    {
        $bundles = [];
        foreach (['/first', '/some/second', '/with space', '/c#', "/it's"] as $directory) {
            $project = $this->root . $directory;
            $this->compile($project);
            $output = $this->compileWithSearchIndex($project, '', '.agent-loop/map/none.sqlite');
            $bundles[] = hash_file('sha256', $output . '/recall.bundle.json');
            foreach (['facts.json', 'recall.bundle.json', 'system.md'] as $artifact) {
                self::assertStringNotContainsString($this->root, (string) file_get_contents($output . '/' . $artifact), $artifact);
            }
            $status = $this->searchStatus($output);
            self::assertSame('.agent-loop/map/none.sqlite', $status['database_path']);
            self::assertSame('Search index is absent: .agent-loop/map/none.sqlite', $status['message']);
            self::assertSame(
                'agent-map search-index build --root=. --index=.agent-loop/map/php-symbols.json --database=.agent-loop/map/none.sqlite',
                $status['recovery_command'],
            );
            self::assertSame($status['message'] . ' Recovery: ' . $status['recovery_command'], $status['reason']);
        }

        self::assertCount(1, array_unique($bundles));
    }

    /** One file has one name, however a caller writes its path. */
    public function testEveryWayToWriteAPathGivesTheSameName(): void
    {
        $project = $this->root . '/project';
        mkdir($project . '/sub', 0o775, true);
        mkdir($this->root . '/outside');
        file_put_contents($this->root . '/outside/x.json', '{}');
        file_put_contents($project . '/v1.json', '{}');
        symlink('v1.json', $project . '/current.json');
        symlink($this->root . '/outside', $project . '/linked');
        symlink($project, $this->root . '/checkout');
        $config = new RecallRootConfig($project . '/.agent-loop/learning', 'constraints/active', $project);
        $previous = (string) getcwd();

        try {
            foreach (['current.json', 'linked/x.json', 'new/deep/s.sqlite'] as $file) {
                foreach ([$project, $project . '/sub/..', $project . '/./sub/../', $this->root . '/checkout', $this->root . '/checkout/sub/..'] as $directory) {
                    self::assertSame($file, $config->projectSourceRef($directory . '/' . $file));
                }
                foreach ([$project => $file, $project . '/sub' => '../' . $file, $this->root => 'project/' . $file] as $directory => $argument) {
                    chdir($directory);
                    self::assertSame($file, $config->projectSourceRef($config->resolveArgument($argument, mayBeMissing: true)), $directory);
                }
            }
            self::assertSame('v1.json', $config->projectSourceRef($project . '/v1.json'));
            self::assertSame($this->root . '/outside/x.json', $config->projectSourceRef($this->root . '/outside/x.json'));
            chdir($project . '/linked');
            self::assertSame('../v1.json', $config->resolveArgument('../v1.json'));
        } finally {
            chdir($previous);
        }
    }

    public function testParentOfALinkIsTheParentOfItsTargetForAMissingFileToo(): void
    {
        $project = $this->root . '/project';
        mkdir($project . '/src', 0o775, true);
        mkdir($this->root . '/shared/sub', 0o775, true);
        file_put_contents($this->root . '/shared/index.json', '{}');
        symlink($this->root . '/shared/sub', $project . '/linked');
        symlink($project . '/src', $this->root . '/shared/back');
        $config = new RecallRootConfig($project . '/.agent-loop/learning', 'constraints/active', $project);
        $previous = (string) getcwd();

        try {
            chdir($project);
            foreach (['index.json', 'index.json#target', 'none.sqlite', 'none.json#target', 'sub/../none.json'] as $file) {
                self::assertSame('linked/../' . $file, $config->resolveArgument('linked/../' . $file, mayBeMissing: true));
                self::assertSame($project . '/linked/../' . $file, $config->projectSourceRef($project . '/linked/../' . $file));
            }
            self::assertSame('../shared/none.sqlite', $config->pathFrom($project, 'linked/../none.sqlite'));
            self::assertSame('none.json#target', $config->projectSourceRef($project . '/linked/../back/../none.json#target'));
            self::assertSame('none.json#target', $config->projectSourceRef($project . '/src/../missing/../none.json#target'));
        } finally {
            chdir($previous);
        }
    }

    public function testSearchIndexBesideTheProjectKeepsItsPath(): void
    {
        $project = $this->root . '/first';
        $this->compile($project);
        mkdir($this->root . '/first-cache');

        $status = $this->searchStatus($this->compileWithSearchIndex($project, '', $this->root . '/first-cache/none.sqlite'));

        self::assertSame($this->root . '/first-cache/none.sqlite', $status['database_path']);
        self::assertSame(
            'agent-map search-index build --root=. --index=.agent-loop/map/php-symbols.json --database=' . $this->root . '/first-cache/none.sqlite',
            $status['recovery_command'],
        );
    }

    /** agent-map reads `--index` and `--database` from the directory that `--root` names. */
    public function testRecoveryCommandOfASubPackageStartsInThatPackage(): void
    {
        $project = $this->root . '/first';
        $this->compile($project);
        mkdir($project . '/packages/a/src', 0o775, true);
        copy($project . '/src/Greeter.php', $project . '/packages/a/src/Greeter.php');

        $status = $this->searchStatus($this->compileWithSearchIndex($project, '/packages/a', 'packages/a/none.sqlite'));

        self::assertSame('packages/a/none.sqlite', $status['database_path']);
        self::assertSame(
            'agent-map search-index build --root=packages/a --index=../../.agent-loop/map/php-symbols.json --database=none.sqlite',
            $status['recovery_command'],
        );
    }

    public function testRecoveryCommandNamesARelativeSearchIndexBesideTheProject(): void
    {
        $project = $this->root . '/first';
        $this->compile($project);
        mkdir($project . '/packages/a', 0o775, true);
        $config = new RecallRootConfig($project . '/.agent-loop/learning', 'constraints/active', $project);
        $previous = (string) getcwd();

        try {
            chdir($project . '/packages');
            self::assertSame('../first-cache/s.sqlite', $config->pathFrom($project, '../../first-cache/s.sqlite'));
            self::assertSame('../../../first-cache/s.sqlite', $config->pathFrom($project . '/packages/a', '../../first-cache/s.sqlite'));
            self::assertSame('../../.agent-loop/map/x.json', $config->pathFrom($project . '/packages/a', $project . '/.agent-loop/map/x.json'));
            self::assertSame('x.json', $config->pathFrom($project . '/packages/a', 'a/x.json'));
            symlink('packages/a', $project . '/linked');
            self::assertSame('../../.agent-loop/map/x.json', $config->pathFrom($project . '/linked', $project . '/.agent-loop/map/x.json'));
            self::assertSame($this->root . '/first-cache/s.sqlite', $config->pathFrom($project . '/packages/a', $this->root . '/first-cache/s.sqlite'));
        } finally {
            chdir($previous);
        }
    }

    private function compileWithSearchIndex(string $project, string $mapRoot, string $searchIndex): string
    {
        return (new RecallCompiler())->compile(new CompileRequest(
            learningRoot: $project . '/.agent-loop/learning',
            taskBrief: $project . '/brief.json',
            outputDirectory: $project . '/out',
            operatingPromptManifests: [$project . '/prompts.json'],
            mapIndex: $project . '/.agent-loop/map/php-symbols.json',
            mapRoot: $project . $mapRoot,
            mapSearchIndex: str_starts_with($searchIndex, '/') ? $searchIndex : $project . '/' . $searchIndex,
            compilationId: 'compilation.DEMO-1',
        ))->outputDirectory;
    }

    /** @return array<string, mixed> */
    private function searchStatus(string $output): array
    {
        /** @var array{facts: list<array{id: string, payload: array<string, mixed>}>} $facts */
        $facts = json_decode((string) file_get_contents($output . '/facts.json'), true, 512, JSON_THROW_ON_ERROR);

        return array_column($facts['facts'], 'payload', 'id')['map.search.status'];
    }

    private function compileFrom(string $directory, string $brief, string $prefix, string $mapRoot): string
    {
        $previous = (string) getcwd();
        chdir($directory);
        try {
            return (new RecallCompiler())->compile(new CompileRequest(
                learningRoot: $prefix . '.agent-loop/learning',
                taskBrief: $brief,
                outputDirectory: $prefix . 'out',
                operatingPromptManifests: [$prefix . 'prompts.json'],
                documentManifests: [$prefix . 'docs/recall.json'],
                mapIndex: $prefix . '.agent-loop/map/php-symbols.json',
                mapRoot: $mapRoot,
                compilationId: 'compilation.DEMO-1',
            ))->bundleSha256;
        } finally {
            chdir($previous);
        }
    }

    private function compile(string $project): CompileResult
    {
        foreach (['src', 'docs', '.agent-loop/learning', '.agent-loop/map'] as $directory) {
            mkdir($project . '/' . $directory, 0o775, true);
        }
        file_put_contents($project . '/src/Greeter.php', "<?php\n\nfinal class Greeter {}\n");
        file_put_contents($project . '/composer.json', '{"name":"demo/app","require":{"php":"^8.3"},"scripts":{"ci":"phpunit"}}');
        file_put_contents($project . '/MEMORY.md', "# Memory\n\n- Use strict types.\n");
        file_put_contents($project . '/docs/greeting.md', "# Greeting\n");
        file_put_contents($project . '/docs/recall.json', '{"schema_version":"1.0","documents":[{"id":"demo.greeting","type":"adr","source":"greeting.md","scope":["/"]}]}');
        file_put_contents($project . '/prompts.json', '{"schema_version":"1.0","prompts":[{"id":"trace","level":1,"template":"Trace the greeting."}]}');
        file_put_contents($project . '/brief.json', '{"schema_version":"1.0","id":"DEMO-1","description":"Greet politely","files":["src/Greeter.php"],"operating_prompts":[{"id":"trace","arguments":{}}]}');
        (new IndexWriter())->write($this->map($project), $project . '/.agent-loop/map/php-symbols.json', 'json');

        return (new RecallCompiler())->compile(new CompileRequest(
            learningRoot: $project . '/.agent-loop/learning',
            taskBrief: $project . '/brief.json',
            outputDirectory: $project . '/.agent-loop/recall/DEMO-1',
            operatingPromptManifests: [$project . '/prompts.json'],
            documentManifests: [$project . '/docs/recall.json'],
            mapIndex: $project . '/.agent-loop/map/php-symbols.json',
            mapRoot: $project,
            compilationId: 'compilation.DEMO-1',
        ));
    }

    private function map(string $project): AgentMapIndex
    {
        $file = $project . '/src/Greeter.php';

        return new AgentMapIndex(
            schemaVersion: '2.0',
            root: $project,
            backend: 'simple',
            files: [new FileEntry('src/Greeter.php', 'sha256:' . hash_file('sha256', $file), '', [])],
            fingerprint: new AnalysisFingerprint('2.2.0', 'sha256:config', 'sha256:lock', 'sha256:sources'),
            localBindings: [LocalBindingEntry::create('method:Greeter::greet', 'name', 'src/Greeter.php', 3, 3, 'string', 'literal')],
        );
    }
}
