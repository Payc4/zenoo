<?php

namespace App\Command;

use App\Course\CourseDocumentParser;
use App\Course\LessonLayouts;
use App\Repository\CourseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Loads reworded lesson text from the course document into lessons that are already in the app,
 * without touching anything else:
 *
 *   php bin/console app:course:update-text lt           (dry run: lists what would change)
 *   php bin/console app:course:update-text lt --apply
 *
 * --previous is the document as it was when the lessons were imported (by default the copy kept in
 * content/courses/imported/; after an update, copy the new document there). A lesson whose text in the
 * app still matches it was never edited in the Course Studio, so it gets the new text. A lesson that
 * differs was edited by hand: it is skipped and listed, so nobody's edits are lost.
 *
 * Kept as they are: slide ids, layouts, transitions, uploaded audio and its "AI voice" tick, the
 * lessons' published/locked state and learners' progress. A Listen screen that already has audio keeps
 * its transcript too, so the words under the player still match the recording.
 */
#[AsCommand(name: 'app:course:update-text', description: 'Load reworded lesson text from the course document, keeping audio and studio edits')]
final class CourseUpdateTextCommand extends Command
{
    /** Fields that aren't text from the document. */
    private const KEEP = ['audio', 'ai_voice'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CourseRepository $courses,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('lang', InputArgument::REQUIRED, 'en or lt (the languages in the course document)')
            ->addOption('previous', null, InputOption::VALUE_REQUIRED, 'The course document as it was when the lessons were imported', 'content/courses/imported/zenoo-dog-wellness.md')
            ->addOption('document', null, InputOption::VALUE_REQUIRED, 'The new course document', 'content/courses/zenoo-dog-wellness.md')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Save the changes (without it, only shows what would change)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $lang = (string) $input->getArgument('lang');
        $meta = ImportCourseCommand::COURSES[$lang] ?? null;
        if (!\in_array($lang, ['en', 'lt'], true) || !$meta) {
            $io->error('The course document has English and Lithuanian lessons only: use en or lt.');
            return Command::INVALID;
        }
        $course = $this->courses->findOneBy(['slug' => $meta['slug']]);
        if (!$course) {
            $io->error("There is no \"{$meta['title']}\" in the app yet: import it first (app:course:import).");
            return Command::FAILURE;
        }
        $read = function (?string $path) use ($io): ?array {
            if (!$path) {
                return null;
            }
            $file = str_starts_with($path, '/') ? $path : $this->projectDir . '/' . $path;
            if (!is_file($file)) {
                $io->error("Can't find $path.");
                return null;
            }
            return (new CourseDocumentParser())->parse((string) file_get_contents($file));
        };
        if (!($old = $read($input->getOption('previous'))) || !($new = $read($input->getOption('document')))) {
            return Command::FAILURE;
        }
        $byNumber = fn (array $lessons) => array_column($lessons, null, 'number');
        $old = $byNumber($old[$lang]);
        $new = $byNumber($new[$lang]);

        $apply = (bool) $input->getOption('apply');
        $updated = $same = 0;
        $skipped = [];
        foreach ($course->getLessons() as $lesson) {
            $n = $lesson->getPosition() + 1;
            $label = "Lesson $n ({$lesson->getTitle()})";
            if (!isset($old[$n], $new[$n])) {
                $skipped[] = "$label: not in both documents";
                continue;
            }
            $current = LessonLayouts::sanitizeSlides($lesson->getSlides());
            $before = LessonLayouts::sanitizeSlides($old[$n]['slides']);
            $after = LessonLayouts::sanitizeSlides($new[$n]['slides']);
            if ($lesson->getTitle() !== mb_substr($old[$n]['title'], 0, 255) || self::text($current) !== self::text($before)) {
                $skipped[] = "$label: edited in the Course Studio since the import, left as it is";
                continue;
            }
            if (array_column($current, 'layout') !== array_column($after, 'layout')) {
                $skipped[] = "$label: the new document has different screens, left as it is";
                continue;
            }
            $slides = [];
            foreach ($current as $i => $slide) {
                $fields = $after[$i]['fields'];
                foreach (self::KEEP as $k) {
                    if (\array_key_exists($k, $slide['fields'])) {
                        $fields[$k] = $slide['fields'][$k];
                    }
                }
                if ($slide['layout'] === 'listen' && trim((string) ($slide['fields']['audio'] ?? '')) !== '') {
                    $fields['script'] = $slide['fields']['script'] ?? '';
                }
                $slides[] = ['id' => $slide['id'], 'layout' => $slide['layout'], 'transition' => $slide['transition'], 'fields' => $fields];
            }
            $title = mb_substr($new[$n]['title'], 0, 255);
            $subtitle = $new[$n]['subtitle'] ? mb_substr($new[$n]['subtitle'], 0, 255) : null;
            if ($slides === $current && $title === $lesson->getTitle() && $subtitle === $lesson->getSubtitle()) {
                $same++;
                continue;
            }
            $updated++;
            $io->writeln(sprintf('%s %s', $apply ? 'Updated' : 'Would update', $label));
            if ($apply) {
                $lesson->setTitle($title)->setSubtitle($subtitle)->setSlides($slides);
            }
        }
        if ($apply) {
            $this->em->flush();
        }
        foreach ($skipped as $s) {
            $io->warning($s);
        }
        $io->success(sprintf('%s: %d lessons %s, %d already up to date, %d skipped.%s', $meta['title'], $updated, $apply ? 'updated' : 'would be updated', $same, \count($skipped), $apply ? '' : ' Nothing saved: add --apply.'));

        return Command::SUCCESS;
    }

    /** The slides' text only (no ids, transitions or uploaded audio), to compare two versions of a lesson. */
    private static function text(array $slides): array
    {
        return array_map(fn (array $s) => ['layout' => $s['layout'], 'fields' => array_diff_key($s['fields'], array_flip(self::KEEP))], $slides);
    }
}
