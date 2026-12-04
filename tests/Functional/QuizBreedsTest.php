<?php

namespace App\Tests\Functional;

/**
 * The quiz's breed list: the 26 hand-written breeds plus every FCI breed from breeds.<locale>.js
 * (tools/breeds/build.py). New breeds show the size photo until their own photo is added.
 */
class QuizBreedsTest extends AppTestCase
{
    private function more(string $locale): array
    {
        $js = file_get_contents(\dirname(__DIR__, 2) . "/public/quiz/breeds.$locale.js");
        $json = substr($js, strpos($js, '=') + 1);

        return json_decode(rtrim(trim($json), ';'), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function contentIds(string $locale): array
    {
        preg_match_all("/\\{ id: '([a-z0-9-]+)', name: /", file_get_contents(\dirname(__DIR__, 2) . "/public/quiz/content.$locale.js"), $m);

        return $m[1];
    }

    public function testEveryLanguageHasAllTheBreeds(): void
    {
        $ids = null;
        foreach (['en', 'lt', 'uk', 'pl'] as $l) {
            $more = $this->more($l);
            $these = array_column($more['breeds'], 'id');
            $this->assertGreaterThanOrEqual(340, \count($these), $l);
            $this->assertSame(\count($these), \count(array_unique($these)), "$l: no breed twice");
            $this->assertSame([], array_values(array_intersect($these, $this->contentIds($l))), "$l: none repeats a hand-written breed");
            $ids ??= $these;
            $this->assertSame($ids, $these, "$l: the same breeds as English");
            foreach ($more['breeds'] as $b) {
                $this->assertNotSame('', trim($b['name']), "$l {$b['id']}");
                $this->assertGreaterThan(40, mb_strlen($b['slide']), "$l {$b['id']} has a fact");
                $this->assertTrue($b['kg'][0] > 0 && $b['kg'][0] <= $b['kg'][1], "$l {$b['id']} weight");
                $this->assertContains($b['energy'], [1, 2, 3, 4, 5]);
            }
            // The common breeds shown before searching all exist.
            $all = array_merge($these, $this->contentIds($l));
            $this->assertSame([], array_values(array_diff($more['popular'], $all)), $l);
        }
        // A few that people look for by another name.
        $en = array_column($this->more('en')['breeds'], null, 'id');
        $this->assertStringContainsString('doberman', $en['dobermann']['also']);
        $lt = array_column($this->more('lt')['breeds'], null, 'id');
        $this->assertStringContainsString('Belgian Shepherd (Malinois)', $lt['malinois']['also'], 'English name searchable on the Lithuanian site');
        $this->assertStringContainsString('Belgijos', $lt['malinois']['slide']);
    }

    public function testTheQuizLoadsTheListAndKnowsWhichBreedsHavePhotos(): void
    {
        foreach (['en' => 'app.myzenoo.com', 'lt' => 'app.zenoo.lt'] as $l => $host) {
            $this->client->request('GET', "https://$host/quiz/", [], [], ['HTTPS' => 'on']);
            $this->assertResponseIsSuccessful();
            $this->assertSelectorExists('script[src^="/quiz/breeds.' . $l . '.js?v="]');
            preg_match('/window\.ZQ_CONFIG = (\{.*?\});/s', $this->client->getResponse()->getContent(), $m);
            $cfg = json_decode($m[1], true);
            $this->assertContains('labrador', $cfg['breedPhotos']);
            $this->assertNotContains('malinois', $cfg['breedPhotos'], 'no photo yet: the size photo is shown');
            $this->assertSame("https://$host/quiz/assets/photos/", $cfg['photoBase']);
        }
    }
}
