<?php

namespace Heritage\Tests\Integration\Generators;

class ViewMakeCommandTest extends TestCase
{
    protected $files = [
        'resources/views/foo.blade.php',
        'tests/Feature/View/FooTest.php',
        'artifacts/contact/resources/views/foo.blade.php',
        'tests/Feature/View/Contact/FooTest.php',
    ];

    public function testItCanGenerateViewFile()
    {
        $this->scribe('make:view', ['name' => 'foo'])
            ->assertExitCode(0);

        $this->assertFilenameExists('resources/views/foo.blade.php');
        $this->assertFilenameNotExists('tests/Feature/View/FooTest.php');
    }

    public function testItCanGenerateViewFileWithTest()
    {
        $this->scribe('make:view', ['name' => 'foo', '--test' => true])
            ->assertExitCode(0);

        $this->assertFilenameExists('resources/views/foo.blade.php');
        $this->assertFilenameExists('tests/Feature/View/FooTest.php');
    }

    /**
     * Verify that passing --artifact writes the Blade view inside the target artifact directory.
     */
    public function testItCanGenerateViewFileInsideArtifact()
    {
        $this->scribe('make:view', ['name' => 'foo', '--artifact' => 'contact'])
            ->assertExitCode(0);

        $this->assertFilenameExists('artifacts/contact/resources/views/foo.blade.php');
        $this->assertFilenameNotExists('resources/views/foo.blade.php');
    }

    /**
     * Verify that passing --artifact with --test scopes the generated test and prefixes the view namespace.
     */
    public function testItCanGenerateArtifactViewFileWithNamespacedTest()
    {
        $this->scribe('make:view', ['name' => 'foo', '--artifact' => 'contact', '--test' => true])
            ->assertExitCode(0);

        $this->assertFilenameExists('artifacts/contact/resources/views/foo.blade.php');
        $this->assertFileContains([
            'namespace Tests\Feature\View\Contact;',
            "contact::foo",
        ], 'tests/Feature/View/Contact/FooTest.php');
    }
}
