<?php

namespace App\Tests\Functional;

use App\Entity\Course;
use App\Entity\Lesson;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** app:course:update-text: reworded lessons go in, studio edits and audio stay. */
final class CourseUpdateTextTest extends AppTestCase
{
    private string $newDoc;

    protected function tearDown(): void
    {
        if (isset($this->newDoc) && is_file($this->newDoc)) {
            unlink($this->newDoc);
        }
        parent::tearDown();
    }

    private function command(string $name, array $args = []): CommandTester
    {
        $t = new CommandTester((new Application(static::$kernel))->find($name));
        $t->execute($args);
        return $t;
    }

    private function lessons(): array
    {
        $this->em->clear();
        $course = $this->em->getRepository(Course::class)->findOneBy(['locale' => 'lt']);
        $out = [];
        foreach ($course->getLessons() as $l) {
            $out[$l->getPosition() + 1] = $l;
        }
        return $out;
    }

    private static function field(Lesson $l, string $layout, string $key): mixed
    {
        foreach ($l->getSlides() as $s) {
            if ($s['layout'] === $layout) {
                return $s['fields'][$key] ?? null;
            }
        }
        return null;
    }

    public function testRewordedTextGoesInWithoutLosingEditsOrAudio(): void
    {
        $this->command('app:course:import', ['--lang' => 'lt']);
        $dir = static::getContainer()->getParameter('kernel.project_dir');
        $doc = (string) file_get_contents($dir . '/content/courses/zenoo-dog-wellness.md');

        $lessons = $this->lessons();
        // Lesson 2 was edited by hand in the studio; lesson 3 got its Listen audio.
        $slides = $lessons[2]->getSlides();
        $slides[0]['fields']['headline'] = 'Agotos pačios pakeista antraštė';
        $lessons[2]->setSlides($slides);
        $slides = $lessons[3]->getSlides();
        foreach ($slides as &$s) {
            if ($s['layout'] === 'listen') {
                $s['fields']['audio'] = '/uploads/lesson-audio/lt-lesson-3.mp3';
                $s['fields']['ai_voice'] = true;
            }
        }
        unset($s);
        $lessons[3]->setSlides($slides);
        $this->em->flush();
        $ids = array_column($lessons[1]->getSlides(), 'id');
        $headline1 = self::field($lessons[1], 'hook', 'headline');
        $headline3 = self::field($lessons[3], 'hook', 'headline');
        $script3 = self::field($lessons[3], 'listen', 'script');

        // The new document rewords the hook headline of lessons 1–3 and lesson 3's Listen script.
        $new = str_replace([$headline1, $headline3, mb_substr(trim(strtok($script3, "\n")), 0, 40)], ['NAUJA 1 antraštė', 'NAUJA 3 antraštė', 'NAUJAS 3 garso tekstas'], $doc);
        $this->assertNotSame($doc, $new);
        $this->newDoc = $dir . '/var/course-new-test.md';
        file_put_contents($this->newDoc, $new);

        $dry = $this->command('app:course:update-text', ['lang' => 'lt', '--previous' => 'content/courses/zenoo-dog-wellness.md', '--document' => $this->newDoc]);
        $this->assertStringContainsString('Would update Lesson 1', $dry->getDisplay());
        $this->assertSame($headline1, self::field($this->lessons()[1], 'hook', 'headline'), 'a dry run saves nothing');

        $run = $this->command('app:course:update-text', ['lang' => 'lt', '--previous' => 'content/courses/zenoo-dog-wellness.md', '--document' => $this->newDoc, '--apply' => true]);
        $this->assertSame(0, $run->getStatusCode(), $run->getDisplay());
        $out = $run->getDisplay();
        $this->assertStringContainsString('edited in the Course Studio', $out);

        $lessons = $this->lessons();
        $this->assertSame('NAUJA 1 antraštė', self::field($lessons[1], 'hook', 'headline'));
        $this->assertSame($ids, array_column($lessons[1]->getSlides(), 'id'), 'slide ids stay (learners\' progress)');
        $this->assertSame('Agotos pačios pakeista antraštė', self::field($lessons[2], 'hook', 'headline'), 'hand edits are never overwritten');
        $this->assertSame('NAUJA 3 antraštė', self::field($lessons[3], 'hook', 'headline'));
        $this->assertSame('/uploads/lesson-audio/lt-lesson-3.mp3', self::field($lessons[3], 'listen', 'audio'));
        $this->assertTrue(self::field($lessons[3], 'listen', 'ai_voice'));
        $this->assertSame($script3, self::field($lessons[3], 'listen', 'script'), 'with audio, the transcript stays as recorded');
    }

    public function testProductionsLessonsTakeTheReviewedText(): void
    {
        // Production imported the course before the Lithuanian review: set the lessons up the same way.
        $this->command('app:course:import', ['--lang' => 'lt']);
        $dir = static::getContainer()->getParameter('kernel.project_dir');
        $old = (new \App\Course\CourseDocumentParser())->parse((string) file_get_contents($dir . '/content/courses/imported/zenoo-dog-wellness.md'));
        $old = array_column($old['lt'], null, 'number');
        foreach ($this->lessons() as $n => $l) {
            $l->setTitle($old[$n]['title'])->setSubtitle($old[$n]['subtitle'] ?: null)->setSlides(\App\Course\LessonLayouts::sanitizeSlides($old[$n]['slides']));
        }
        $this->em->flush();
        $this->assertSame('Išmatų apžvalga', $this->lessons()[1]->getTitle());

        $run = $this->command('app:course:update-text', ['lang' => 'lt', '--apply' => true]);
        $this->assertStringContainsString('30 lessons updated, 0 already up to date, 0 skipped', preg_replace('/\s+/', ' ', $run->getDisplay()));
        $this->assertSame('Ką apie šuns sveikatą pasako išmatos?', $this->lessons()[1]->getTitle());
    }
}
