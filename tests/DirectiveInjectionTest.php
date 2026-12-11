<?php

namespace KnifeLemon\CommentTemplate\Tests;

use PHPUnit\Framework\TestCase;
use KnifeLemon\CommentTemplate\DirectiveGuard;
use KnifeLemon\CommentTemplate\Engine;

/**
 * Directives that arrive through data (user input, saved HTML, JSON) must never be processed.
 * Only directives written in template files run, and file directives stay inside the skin path.
 */
class DirectiveInjectionTest extends TestCase
{
    private Engine $engine;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'comment_template_inject_' . uniqid();
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'css', 0777, true);
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'img', 0777, true);
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'public');
        file_put_contents($this->tempDir . '/secret.txt', 'TOPSECRET');

        $this->engine = new Engine('', $this->tempDir . DIRECTORY_SEPARATOR . 'templates', '', '.php');
        $this->engine->setPublicPath($this->tempDir . DIRECTORY_SEPARATOR . 'public');
        $this->engine->setAssetPath('assets');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    private function render(string $name, string $source, array $data): string
    {
        file_put_contents($this->tempDir . '/templates/' . $name . '.php', $source);
        return $this->engine->fetch($name, $data);
    }

    public function testEchoFromDataNeverRuns()
    {
        $result = $this->render('echo', '<p><?= $name ?></p><b><!--@echo(1 + 1)--></b>', [
            'name' => "<!--@echo(strtoupper('pwned'))-->",
        ]);

        $this->assertStringContainsString("<!--@echo(strtoupper('pwned'))-->", $result);
        $this->assertStringNotContainsString('PWNED', $result);
        $this->assertStringContainsString('<b>2</b>', $result);
    }

    public function testEchoInsideJsonFromDataNeverRuns()
    {
        $result = $this->render('json', '<script>var d = <?= json_encode($row) ?>;</script>', [
            'row' => ['title' => "<!--@echo(str_repeat('X', 3))-->"],
        ]);

        $this->assertStringNotContainsString('XXX', $result);
    }

    public function testBase64FromDataCannotReadFiles()
    {
        $result = $this->render('b64', '<img src="<?= $src ?>">', [
            'src' => '<!--@base64(../secret.txt)-->',
        ]);

        $this->assertStringNotContainsString(base64_encode('TOPSECRET'), $result);
    }

    public function testBase64InTemplateCannotLeaveSkinPath()
    {
        $result = $this->render('b64t', '<img src="<!--@base64(../secret.txt)-->">', []);

        $this->assertStringNotContainsString(base64_encode('TOPSECRET'), $result);
    }

    public function testCssFromDataIsNotBundled()
    {
        file_put_contents($this->tempDir . '/templates/css/a.css', 'body { color: red; }');
        $result = $this->render('css', '<html><head></head><body><?= $bio ?></body></html>', [
            'bio' => '<!--@css(css/a.css)--><!--@css(../secret.txt)-->',
        ]);

        $this->assertStringNotContainsString('<link', $result);
    }

    public function testVariableFromDataIsNotReplaced()
    {
        $result = $this->render('vars', '<p><?= $bio ?></p><h1>{$title}</h1>', [
            'bio'    => 'hi {$secret}',
            'secret' => 'S3CRET',
            'title'  => 'Hello',
        ]);

        $this->assertStringContainsString('hi {$secret}', $result);
        $this->assertStringNotContainsString('S3CRET', $result);
        $this->assertStringContainsString('<h1>Hello</h1>', $result);
    }

    public function testImportAndLayoutFromDataAreIgnored()
    {
        file_put_contents($this->tempDir . '/templates/partial.php', 'PARTIAL');
        file_put_contents($this->tempDir . '/templates/frame.php', 'FRAME <!--@contents-->');
        $result = $this->render('imp', '<p><?= $bio ?></p>', [
            'bio' => '<!--@layout(frame)--><!--@import(partial)-->',
        ]);

        $this->assertStringNotContainsString('PARTIAL', $result);
        $this->assertStringNotContainsString('FRAME', $result);
    }

    public function testCommentOpenerFromDataDoesNotSwallowContent()
    {
        $result = $this->render('cmt', '<p><?= $bio ?></p><b>keep</b>{* note *}<i>end</i>', [
            'bio' => 'look {*',
        ]);

        $this->assertStringContainsString('<b>keep</b>', $result);
        $this->assertStringNotContainsString('note', $result);
        $this->assertStringContainsString('<i>end</i>', $result);
    }

    public function testAssetFromDataOnlyForPlainFilesInsideSkinPath()
    {
        file_put_contents($this->tempDir . '/templates/img/a.png', 'png');
        file_put_contents($this->tempDir . '/templates/config.php', '<?php return "x";');
        $result = $this->render('asset', '<p><?= $a ?></p><p><?= $b ?></p><p><?= $c ?></p>', [
            'a' => '<!--@asset(img/a.png)-->',
            'b' => '<!--@asset(../secret.txt)-->',
            'c' => '<!--@asset(config.php)-->',
        ]);

        $this->assertStringContainsString('<p>/assets/img/a.png</p>', $result);
        $this->assertStringContainsString('<!--@asset(../secret.txt)-->', $result);
        $this->assertStringContainsString('<!--@asset(config.php)-->', $result);
        $this->assertFileDoesNotExist($this->tempDir . '/public/secret.txt');
        $this->assertFileDoesNotExist($this->tempDir . '/public/assets/config.php');
    }

    public function testGuardPathRules()
    {
        $skin = $this->tempDir . DIRECTORY_SEPARATOR . 'templates';
        file_put_contents($skin . '/img/b.png', 'png');

        $this->assertNotNull(DirectiveGuard::resolveInside($skin, '/img/b.png'));
        $this->assertNull(DirectiveGuard::resolveInside($skin, '../secret.txt'));
        $this->assertNull(DirectiveGuard::resolveInside($skin, 'img/../../secret.txt'));
        $this->assertNull(DirectiveGuard::resolveInside($skin, 'img\\..\\..\\secret.txt'));
        $this->assertNull(DirectiveGuard::resolveInside($skin, 'php://filter/resource=x'));
        $this->assertNull(DirectiveGuard::resolveInside($skin, 'img/missing.png'));
        $this->assertTrue(DirectiveGuard::isSafeAssetPath('a/b.WOFF2'));
        $this->assertFalse(DirectiveGuard::isSafeAssetPath('a/b.php'));
        $this->assertFalse(DirectiveGuard::isSafeAssetPath('.env'));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $file) {
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
