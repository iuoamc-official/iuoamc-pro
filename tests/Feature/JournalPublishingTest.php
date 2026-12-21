<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\JournalWorkflowMail;
use App\Models\ContentArticle;
use App\Models\ContentSection;
use App\Models\Journal;
use App\Models\JournalArticle;
use App\Models\JournalAuthor;
use App\Models\JournalEditorialMember;
use App\Models\JournalIssue;
use App\Models\JournalNotificationOutbox;
use App\Models\JournalReview;
use App\Models\JournalSection;
use App\Models\JournalSubmission;
use App\Models\JournalSubmissionRevision;
use App\Models\Role;
use App\Models\User;
use App\Services\ArticleBodyFormatter;
use App\Services\JournalCrossrefClient;
use App\Services\JournalNotificationService;
use App\Services\JournalWorkflow;
use App\Services\PublicAiKnowledge;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class JournalPublishingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_09_07_160000_create_iuoamc_core_foundation.php',
            '2026_09_07_230000_add_integrity_to_audit_logs.php',
            '2026_09_10_060000_create_public_site_content.php',
            '2026_09_11_150000_create_scientific_journal_core.php',
            '2026_09_11_160000_create_journal_submission_pipeline.php',
            '2026_09_11_170000_create_journal_prelaunch_operations.php',
            '2026_09_11_180000_add_publication_assets_to_journal_articles.php',
            '2026_09_11_190000_assign_wicp_test_placeholders.php',
            '2026_09_12_120000_create_editorial_sections_and_public_articles.php',
            '2026_09_12_130000_expand_public_article_sections.php',
            '2026_09_12_140000_add_legacy_provenance_to_content_articles.php',
            '2026_09_12_160000_add_pdf_downloads_to_content_articles.php',
            '2026_09_12_170000_add_scholarly_interoperability_to_journal_articles.php',
            '2026_09_12_180000_add_revision_intake_and_review_reminders.php',
            '2026_09_13_000000_create_journal_submission_accounts.php',
            '2026_09_13_010000_add_journal_editorial_collaboration.php',
        ] as $migrationFile) {
            $migration = require database_path('migrations/'.$migrationFile);
            $migration->up();
        }
    }

    public function test_public_catalog_separates_research_from_professional_articles_and_hides_drafts(): void
    {
        $this->enablePublicLaunch();
        $research = $this->createArticle('peer_reviewed_research', 'published', 'Circular Tasting Research');
        $professional = $this->createArticle('professional_article', 'published', 'Restaurant Tasting Practice');
        $draft = $this->createArticle('peer_reviewed_research', 'draft', 'Hidden Research Draft');

        $this->get('/en/journal')
            ->assertOk()
            ->assertSee('Peer-reviewed scientific research')
            ->assertSee('Editorial professional article — not peer reviewed')
            ->assertSee($research->translation('en')->title)
            ->assertSee($professional->translation('en')->title)
            ->assertDontSee($draft->translation('en')->title);
    }

    public function test_public_journal_kickers_follow_the_selected_language(): void
    {
        $this->enablePublicLaunch();

        $this->get('/ar/journal')
            ->assertOk()
            ->assertSee('MCIJ · النشر العلمي')
            ->assertDontSee('SCHOLARLY PUBLISHING');

        $this->get('/fr/journal/author-guidelines')
            ->assertOk()
            ->assertSee('MCIJ · Auteurs')
            ->assertDontSee('MCIJ · AUTHORS');
    }

    public function test_public_catalog_filters_articles_by_managed_section(): void
    {
        $this->enablePublicLaunch();
        $sensory = JournalSection::query()->where('slug', 'sensory-science')->firstOrFail();
        $hospitality = JournalSection::query()->where('slug', 'hospitality-management')->firstOrFail();
        $included = $this->createArticle('professional_article', 'published', 'Sensory section article');
        $excluded = $this->createArticle('professional_article', 'published', 'Hospitality section article');
        $included->sections()->attach($sensory);
        $excluded->sections()->attach($hospitality);

        $this->get('/en/journal?section=sensory-science')
            ->assertOk()->assertSee('Sensory section article')->assertDontSee('Hospitality section article');
    }

    public function test_general_articles_publish_directly_and_drafts_never_appear_publicly(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('editorial/articles/unsupported.webp', 'invalid-image-data');
        $section = ContentSection::query()->where('slug', 'culinary-knowledge')->firstOrFail();
        ContentArticle::query()->create([
            'record_uuid' => (string) Str::uuid(), 'content_section_id' => $section->id, 'slug' => 'public-culinary-story',
            'title' => ['ar' => 'قصة طهوية عامة', 'en' => 'Public culinary story', 'fr' => 'Récit culinaire public'],
            'excerpt' => ['ar' => 'ملخص عام', 'en' => 'Public summary', 'fr' => 'Résumé public'],
            'body' => ['ar' => 'نص عام', 'en' => 'Public editorial body', 'fr' => 'Texte éditorial public'],
            'seo_title' => ['ar' => 'قصة', 'en' => 'Story', 'fr' => 'Récit'], 'seo_description' => ['ar' => 'وصف', 'en' => 'Description', 'fr' => 'Description'],
            'author_name' => 'Ahmad Maadarani', 'publisher_name' => 'Ahmad Maadarani', 'cover_image_path' => 'editorial/articles/unsupported.webp', 'status' => 'published', 'published_at' => now(),
        ]);
        ContentArticle::query()->create([
            'record_uuid' => (string) Str::uuid(), 'content_section_id' => $section->id, 'slug' => 'private-editorial-draft',
            'title' => ['ar' => 'مسودة خاصة', 'en' => 'Private editorial draft', 'fr' => 'Brouillon privé'],
            'excerpt' => ['ar' => 'خاص', 'en' => 'Private', 'fr' => 'Privé'], 'body' => ['ar' => 'خاص', 'en' => 'Private', 'fr' => 'Privé'],
            'seo_title' => ['ar' => 'خاص', 'en' => 'Private', 'fr' => 'Privé'], 'seo_description' => ['ar' => 'خاص', 'en' => 'Private', 'fr' => 'Privé'],
            'author_name' => 'Ahmad Maadarani', 'publisher_name' => 'Ahmad Maadarani', 'status' => 'draft',
        ]);

        $this->get('/en/articles')->assertOk()->assertSee('Public culinary story')->assertDontSee('Private editorial draft');
        $this->get('/en/articles/public-culinary-story')
            ->assertOk()
            ->assertSee('<p>Public editorial body</p>', false)
            ->assertSee('Download article PDF')
            ->assertSee('hreflang="x-default"', false)
            ->assertSee('Ahmad Maadarani');
        $this->get('/en/articles/public-culinary-story/pdf')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertSame(1, ContentArticle::query()->where('slug', 'public-culinary-story')->value('pdf_downloads_count'));
        $this->get('/en/articles/private-editorial-draft')->assertNotFound();
        $this->get('/en/articles/private-editorial-draft/pdf')->assertNotFound();
    }

    public function test_general_article_pdf_streams_large_html_in_safe_chunks(): void
    {
        $section = ContentSection::query()->where('slug', 'culinary-knowledge')->firstOrFail();
        $paragraph = str_repeat('Evidence based culinary analysis ', 80);
        $body = implode("\n\n", array_fill(0, 500, $paragraph));
        $article = ContentArticle::query()->create([
            'record_uuid' => (string) Str::uuid(),
            'content_section_id' => $section->id,
            'slug' => 'large-public-culinary-article',
            'title' => ['ar' => 'مقال طهوي طويل', 'en' => 'Large culinary article', 'fr' => 'Article culinaire long'],
            'excerpt' => ['ar' => 'ملخص', 'en' => 'Summary', 'fr' => 'Résumé'],
            'body' => ['ar' => $body, 'en' => $body, 'fr' => $body],
            'seo_title' => ['ar' => 'مقال', 'en' => 'Article', 'fr' => 'Article'],
            'seo_description' => ['ar' => 'وصف', 'en' => 'Description', 'fr' => 'Description'],
            'author_name' => 'Ahmad Maadarani',
            'publisher_name' => 'Ahmad Maadarani',
            'status' => 'published',
            'published_at' => now(),
        ]);

        $this->get('/en/articles/'.$article->slug.'/pdf')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_general_article_formatter_creates_safe_semantic_blocks(): void
    {
        $html = app(ArticleBodyFormatter::class)->toHtml("## Culinary heading\n\nEvidence <script>alert(1)</script>\n\n- First\n- Second");

        $this->assertStringContainsString('<h2>Culinary heading</h2>', $html);
        $this->assertStringContainsString('<p>Evidence &lt;script&gt;alert(1)&lt;/script&gt;</p>', $html);
        $this->assertStringContainsString('<ul><li>First</li><li>Second</li></ul>', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_public_article_section_filters_by_the_explicit_section_relationship(): void
    {
        $includedSection = ContentSection::query()->where('slug', 'recipes-techniques')->firstOrFail();
        $excludedSection = ContentSection::query()->where('slug', 'news')->firstOrFail();
        foreach ([
            [$includedSection, 'section-included-article', 'Included recipe article'],
            [$excludedSection, 'section-excluded-article', 'Excluded news article'],
        ] as [$section, $slug, $title]) {
            ContentArticle::query()->create([
                'record_uuid' => (string) Str::uuid(),
                'content_section_id' => $section->id,
                'slug' => $slug,
                'title' => ['ar' => $title, 'en' => $title, 'fr' => $title],
                'excerpt' => ['ar' => 'ملخص', 'en' => 'Summary', 'fr' => 'Résumé'],
                'body' => ['ar' => 'نص', 'en' => 'Body', 'fr' => 'Texte'],
                'seo_title' => ['ar' => $title, 'en' => $title, 'fr' => $title],
                'seo_description' => ['ar' => 'وصف', 'en' => 'Description', 'fr' => 'Description'],
                'author_name' => 'Ahmad Maadarani',
                'publisher_name' => 'Ahmad Maadarani',
                'status' => 'published',
                'published_at' => now(),
            ]);
        }

        $this->get('/en/articles/sections/'.$includedSection->slug)
            ->assertOk()
            ->assertSee('Included recipe article')
            ->assertDontSee('Excluded news article');
    }

    public function test_public_article_taxonomy_matches_the_iuoamc_editorial_identity(): void
    {
        $this->assertDatabaseHas('content_sections', ['slug' => 'news', 'sort_order' => 10, 'status' => 'active']);
        $this->assertDatabaseHas('content_sections', ['slug' => 'recipes-techniques', 'sort_order' => 20, 'status' => 'active']);
        $this->assertDatabaseHas('content_sections', ['slug' => 'chef-success-stories', 'sort_order' => 30, 'status' => 'active']);
        $this->assertDatabaseHas('content_sections', ['slug' => 'competitions-achievements', 'sort_order' => 40, 'status' => 'active']);
        $this->assertDatabaseHas('content_sections', ['slug' => 'culinary-heritage', 'status' => 'active']);
        $this->assertDatabaseHas('content_sections', ['slug' => 'training-career', 'status' => 'active']);
        $this->assertDatabaseHas('content_sections', ['slug' => 'health-nutrition', 'status' => 'active']);
        $this->assertSame(12, ContentSection::query()->active()->count());
    }

    public function test_six_legacy_articles_are_imported_as_multilingual_private_drafts_with_provenance(): void
    {
        Storage::fake('public');
        Http::fake(function (HttpRequest $request) {
            if (str_contains($request->url(), '/uploads/posts/')) {
                return Http::response('webp-image', 200, ['Content-Type' => 'image/webp']);
            }

            preg_match('~/([a-z]{2})/blog/post/(\d+)~', $request->url(), $matches);
            $locale = $matches[1] ?? 'en';
            $id = $matches[2] ?? '0';

            return Http::response(<<<HTML
                <html><head>
                <meta name="description" content="Legacy summary {$id} {$locale}">
                <meta property="og:image" content="https://www.iuoamc.uk/uploads/posts/{$id}.webp">
                <meta property="article:published_time" content="2024-01-17T00:11:21+00:00">
                <link rel="canonical" href="https://www.iuoamc.uk/{$locale}/blog/post/{$id}">
                </head><body><h1>Legacy article {$id} {$locale}</h1>
                <div class="prose max-w-none"><h2>Heading</h2><p>Professional culinary article body.</p><ul><li>Evidence</li></ul></div>
                </body></html>
                HTML);
        });

        $this->artisan('content:import-legacy-articles')
            ->expectsOutputToContain('CREATED=6')
            ->expectsOutputToContain('STATUS=DRAFT')
            ->assertSuccessful();

        $this->assertSame(6, ContentArticle::query()->where('status', 'draft')->count());
        $article = ContentArticle::query()->where('slug', 'kitchen-leadership-chef-as-team-builder')->firstOrFail();
        $this->assertSame('Legacy article 251 ar', $article->title['ar']);
        $this->assertSame('Legacy article 251 en', $article->title['en']);
        $this->assertSame('Legacy article 251 fr', $article->title['fr']);
        $this->assertSame('https://www.iuoamc.uk/ar/blog/post/251', $article->source_url);
        $this->assertNotNull($article->original_published_at);
        Storage::disk('public')->assertExists('editorial/articles/legacy/251.webp');
        $this->get('/ar/articles/kitchen-leadership-chef-as-team-builder')->assertNotFound();

        $this->artisan('content:import-legacy-articles')
            ->expectsOutputToContain('CREATED=0')
            ->expectsOutputToContain('SKIPPED_EXISTING=6')
            ->assertSuccessful();
        $this->assertSame(6, ContentArticle::query()->count());

        $this->artisan('content:import-legacy-articles', [
            '--refresh' => true,
            '--confirm' => 'REFRESH-6-LEGACY-ARTICLES',
        ])->expectsOutputToContain('REFRESHED=6')->assertSuccessful();
        $article->refresh();
        $this->assertStringContainsString('## Heading', $article->body['en']);
        $this->assertSame('draft', $article->status);
    }

    public function test_unauthenticated_editorial_request_redirects_to_localized_login(): void
    {
        $this->get('/en/control/journal')
            ->assertRedirect(route('login', ['locale' => 'en']));
    }

    public function test_author_submission_resources_are_public_but_the_intake_form_is_not_indexable(): void
    {
        $this->enablePublicLaunch();
        $this->get('/en/journal/author-guidelines')
            ->assertOk()
            ->assertSee('iuoamc-journal-1.0.0.css?v=', false)
            ->assertSee('Originality and authorship')
            ->assertSee('Anonymous peer-review file')
            ->assertSee('Artificial intelligence disclosure')
            ->assertSee('Editorial timetable and communication');

        $this->get('/en/journal/submit')
            ->assertOk()
            ->assertSee('noindex,nofollow,noarchive', false)
            ->assertSee('Submit for editorial screening');
    }

    public function test_editorial_workspace_is_private_and_not_indexable(): void
    {
        $user = $this->superAdmin();

        $this->actingAs($user)->get('/en/control/journal')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    public function test_editor_can_open_professional_article_details(): void
    {
        $article = $this->createArticle('professional_article', 'draft', 'Professional detail view');
        $user = $this->superAdmin();

        $this->actingAs($user)->get('/ar/control/journal/articles/'.$article->id)
            ->assertOk()
            ->assertSee($article->article_code)
            ->assertSee('name="publication_pdf"', false);
    }

    public function test_peer_reviewed_research_cannot_be_accepted_before_peer_review(): void
    {
        $article = $this->createArticle('peer_reviewed_research', 'initial_screening', 'Research awaiting review');
        $user = $this->superAdmin();

        $this->expectException(ValidationException::class);

        app(JournalWorkflow::class)->transition($user, $article->id, $article->lock_version, 'accept');
    }

    public function test_professional_article_can_be_published_directly_without_research_procedures(): void
    {
        $this->installIntegrityKeys();
        $article = $this->createArticle('professional_article', 'draft', 'Direct editorial article');
        $publisher = $this->superAdmin();

        $published = app(JournalWorkflow::class)->transition(
            $publisher,
            $article->id,
            $article->lock_version,
            'publish_professional'
        );

        $this->assertSame('published', $published->status);
        $this->assertSame(1, $published->version_of_record);
        $this->assertSame(0, $published->reviews()->count());
        $this->assertDatabaseHas('journal_article_versions', [
            'journal_article_id' => $published->id,
            'kind' => 'version_of_record',
        ]);
    }

    public function test_public_ai_knowledge_links_only_launched_published_articles(): void
    {
        $published = $this->createArticle('professional_article', 'published', 'Circular Restaurant Tasting');
        $draft = $this->createArticle('professional_article', 'draft', 'Private Draft Tasting');

        $locked = app(PublicAiKnowledge::class)->forQuestion('en', 'Circular Restaurant Tasting');
        $this->assertFalse(collect($locked['sources'])->contains(
            fn (array $source): bool => str_contains($source['url'], '/journal/articles/'),
        ));
        $this->assertStringNotContainsString('Circular Restaurant Tasting', $locked['context']);

        $this->enablePublicLaunch();
        $result = app(PublicAiKnowledge::class)->forQuestion('en', 'Circular Restaurant Tasting');

        $this->assertSame('Circular Restaurant Tasting', $result['sources'][0]['title']);
        $this->assertSame(
            route('journal.public.articles.show', ['locale' => 'en', 'article' => $published->slug]),
            $result['sources'][0]['url'],
        );
        $this->assertStringContainsString('Controlled scholarly content.', $result['context']);
        $this->assertStringNotContainsString('Private Draft Tasting', $result['context']);
    }

    public function test_public_ai_knowledge_understands_the_current_article_page(): void
    {
        $this->enablePublicLaunch();
        $article = $this->createArticle('professional_article', 'published', 'Sensory Memory in Restaurants');

        $result = app(PublicAiKnowledge::class)->forQuestion(
            'en',
            'Explain this article',
            '/en/journal/articles/'.$article->slug,
        );

        $this->assertSame('Sensory Memory in Restaurants', $result['sources'][0]['title']);
    }

    public function test_public_ai_knowledge_understands_general_article_sections(): void
    {
        $section = ContentSection::query()->where('slug', 'recipes-techniques')->firstOrFail();
        $result = app(PublicAiKnowledge::class)->forQuestion(
            'en',
            'Explain this editorial section',
            '/en/articles/sections/'.$section->slug,
        );

        $this->assertSame($section->localized('name', 'en'), $result['sources'][0]['title']);
        $this->assertSame(
            route('public.articles.sections.show', ['locale' => 'en', 'section' => $section]),
            $result['sources'][0]['url'],
        );
        $this->assertStringContainsString($section->localized('description', 'en'), $result['context']);
    }

    public function test_public_ai_knowledge_covers_journal_policies_guidelines_and_submission(): void
    {
        $this->enablePublicLaunch();

        $policies = app(PublicAiKnowledge::class)->forQuestion(
            'en',
            'What is the artificial intelligence policy?',
            '/en/journal/policies',
        );
        $this->assertSame('Editorial policies', $policies['sources'][0]['title']);
        $this->assertStringContainsString('AI tools cannot be credited as authors', $policies['context']);

        $guidelines = app(PublicAiKnowledge::class)->forQuestion(
            'en',
            'What must an author prepare?',
            '/en/journal/author-guidelines',
        );
        $this->assertSame('Author guidelines', $guidelines['sources'][0]['title']);
        $this->assertStringContainsString('Prepare the complete manuscript', $guidelines['context']);

        $submission = app(PublicAiKnowledge::class)->forQuestion(
            'en',
            'How does this submission page protect my manuscript?',
            '/en/journal/submit',
        );
        $this->assertSame('Submit scientific research', $submission['sources'][0]['title']);
        $this->assertStringContainsString('Files are stored outside the public catalogue', $submission['context']);
    }

    public function test_public_ai_knowledge_exposes_only_published_issues_and_consented_editorial_members(): void
    {
        $this->enablePublicLaunch();
        $journal = Journal::query()->firstOrFail();
        $editor = $this->superAdmin();
        JournalIssue::query()->create([
            'journal_id' => $journal->id,
            'volume' => 11,
            'number' => 1,
            'slug' => 'public-ai-issue',
            'title' => ['ar' => 'عدد عام', 'en' => 'Public AI Issue', 'fr' => 'Numéro IA public'],
            'description' => ['ar' => 'وصف', 'en' => 'Published culinary research issue', 'fr' => 'Description'],
            'status' => 'published',
            'published_at' => now(),
            'created_by' => $editor->id,
            'updated_by' => $editor->id,
        ]);
        JournalIssue::query()->create([
            'journal_id' => $journal->id,
            'volume' => 12,
            'number' => 1,
            'slug' => 'private-ai-issue',
            'title' => ['ar' => 'مسودة عدد', 'en' => 'Private Draft Issue', 'fr' => 'Brouillon privé'],
            'description' => ['ar' => 'خاص', 'en' => 'Private issue description', 'fr' => 'Privé'],
            'status' => 'draft',
            'created_by' => $editor->id,
            'updated_by' => $editor->id,
        ]);
        foreach ([
            ['Consented Public Editor', 'active', now()],
            ['Private Draft Editor', 'draft', null],
        ] as [$name, $status, $consentedAt]) {
            JournalEditorialMember::query()->create([
                'record_uuid' => (string) Str::uuid(),
                'journal_id' => $journal->id,
                'name' => $name,
                'role' => 'editor_in_chief',
                'status' => $status,
                'sort_order' => 1,
                'consented_at' => $consentedAt,
                'created_by' => $editor->id,
                'updated_by' => $editor->id,
            ]);
        }

        $issue = app(PublicAiKnowledge::class)->forQuestion(
            'en',
            'Explain this issue',
            '/en/journal/issues/public-ai-issue',
        );
        $this->assertSame('Public AI Issue', $issue['sources'][0]['title']);
        $this->assertStringNotContainsString('Private Draft Issue', $issue['context']);

        $governance = app(PublicAiKnowledge::class)->forQuestion(
            'en',
            'Who is on the editorial board?',
            '/en/journal/editorial-governance',
        );
        $this->assertStringContainsString('Consented Public Editor', $governance['context']);
        $this->assertStringNotContainsString('Private Draft Editor', $governance['context']);
    }

    public function test_scientific_research_cannot_use_direct_professional_publication(): void
    {
        $article = $this->createArticle('peer_reviewed_research', 'draft', 'Research requiring review');
        $publisher = $this->superAdmin();

        $this->expectException(ValidationException::class);

        app(JournalWorkflow::class)->transition(
            $publisher,
            $article->id,
            $article->lock_version,
            'publish_professional'
        );
    }

    public function test_publishing_creates_an_immutable_version_of_record(): void
    {
        $this->installIntegrityKeys();
        $article = $this->createArticle('peer_reviewed_research', 'ready_to_publish', 'Immutable research record');
        $user = $this->superAdmin();

        $published = app(JournalWorkflow::class)->transition($user, $article->id, $article->lock_version, 'publish');

        $this->assertSame('published', $published->status);
        $this->assertSame(1, $published->version_of_record);
        $this->assertSame(64, strlen((string) $published->version_of_record_hash));
        $this->assertDatabaseHas('journal_article_versions', [
            'journal_article_id' => $published->id,
            'version' => 1,
            'payload_sha256' => $published->version_of_record_hash,
        ]);

        $this->expectException(LogicException::class);
        $published->translations->first()->update(['title' => 'Silent replacement']);
    }

    public function test_two_completed_reviews_allow_research_acceptance(): void
    {
        $this->installIntegrityKeys();
        $article = $this->createArticle('peer_reviewed_research', 'under_review', 'Independently reviewed research');
        $editor = $this->superAdmin();
        $this->completedReview($article, $editor);
        $this->completedReview($article, $editor, overrides: ['round' => 2]);

        $accepted = app(JournalWorkflow::class)->transition($editor, $article->id, $article->lock_version, 'accept');

        $this->assertSame('accepted', $accepted->status);
        $this->assertNotNull($accepted->accepted_at);
        $this->assertDatabaseHas('journal_editorial_decisions', [
            'journal_article_id' => $accepted->id,
            'decision' => 'accepted',
            'issued_by' => $editor->id,
        ]);
    }

    public static function invalidReviewPairs(): iterable
    {
        yield 'same person across two rounds' => ['duplicate'];
        yield 'deciding editor as reviewer' => ['editor'];
        yield 'author as reviewer' => ['author'];
        yield 'author as deciding editor' => ['self-acceptance'];
        yield 'no confirmation of independence' => ['missing-confirmation'];
        yield 'no invitation response' => ['missing-response'];
        yield 'no submission time' => ['missing-submission'];
        yield 'pending review' => ['pending'];
        yield 'conflict on completed report' => ['conflict'];
        yield 'later conflict supersedes earlier report' => ['later-conflict'];
        yield 'later open review supersedes earlier report' => ['later-invitation'];
        yield 'no recommendation' => ['no-recommendation'];
        yield 'future report' => ['future'];
    }

    #[DataProvider('invalidReviewPairs')]
    public function test_research_acceptance_requires_independent_reviewers_and_editor(string $case): void
    {
        $this->freezeTime();
        $this->installIntegrityKeys();
        $article = $this->createArticle('peer_reviewed_research', 'under_review', 'Confidential assessment');
        $editor = $this->superAdmin();
        $first = $this->completedReview($article, $editor);
        $reviewer = match ($case) {
            'duplicate' => $first->reviewer,
            'editor' => $editor,
            default => User::factory()->create(['status' => 'active']),
        };
        if (in_array($case, ['author', 'self-acceptance'], true)) {
            $address = $case === 'author' ? $reviewer->email : $editor->email;
            $article->authors->first()->update(['email' => ' '.strtoupper($address).' ']);
        }
        $invalidFields = match ($case) {
            'duplicate' => ['round' => 2],
            'missing-confirmation' => ['independence_confirmed_at' => null],
            'missing-response' => ['responded_at' => null],
            'missing-submission' => ['submitted_at' => null],
            'pending' => ['status' => 'in_progress'],
            'conflict' => ['conflict_status' => 'declared'],
            'no-recommendation' => ['recommendation' => null],
            'future' => ['submitted_at' => now()->addDay()],
            default => [],
        };
        $this->completedReview($article, $editor, $reviewer, $invalidFields);
        if (in_array($case, ['later-conflict', 'later-invitation'], true)) {
            $article->reviews()->create([
                'reviewer_id' => $reviewer->id,
                'round' => 2,
                'status' => $case === 'later-conflict' ? 'conflict_declared' : 'invited',
                'assigned_by' => $editor->id,
            ]);
        }

        try {
            app(JournalWorkflow::class)->transition($editor, $article->id, $article->lock_version, 'accept');
            $this->fail('Acceptance must not be recorded without independent assessment.');
        } catch (ValidationException $error) {
            $message = $case === 'self-acceptance'
                ? trans('journal.errors.transition')
                : trans('journal.errors.research_review_required', ['count' => 2]);
            $this->assertSame(['action' => [$message]], $error->errors());
        }
        $this->assertSame('under_review', $article->fresh()->status);
        $this->assertDatabaseMissing('journal_editorial_decisions', ['journal_article_id' => $article->id, 'decision' => 'accepted']);
        $this->assertDatabaseMissing('journal_notification_outbox', ['event' => 'article_accepted']);
    }

    public function test_linked_author_cannot_accept_their_own_submission_after_changing_email(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        $author = $this->superAdmin();
        $author->update(['email' => 'author@example.test']);
        $this->actingAs($author)->post('/en/journal/submit', $this->validSubmissionPayload())->assertRedirect();
        $submission = JournalSubmission::query()->firstOrFail();
        $this->assertSame($author->id, $submission->accountLink->user_id);
        $author->update(['email' => 'changed@example.test']);
        $editor = $this->superAdmin();
        $this->actingAs($editor)->post('/en/control/journal/submissions/'.$submission->id.'/convert')->assertRedirect();
        $article = $submission->fresh()->convertedArticle;
        foreach (['submit', 'screen', 'send_review'] as $action) {
            $article = app(JournalWorkflow::class)->transition($editor, $article->id, $article->lock_version, $action);
        }
        $this->completedReview($article, $editor);
        $this->completedReview($article, $editor);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(trans('journal.errors.transition'));
        app(JournalWorkflow::class)->transition($author, $article->id, $article->lock_version, 'accept');
    }

    public function test_reviewer_cannot_open_an_unassigned_editorial_record(): void
    {
        $assigned = $this->createArticle('peer_reviewed_research', 'under_review', 'Assigned record');
        $unassigned = $this->createArticle('peer_reviewed_research', 'under_review', 'Unassigned record');
        $reviewer = User::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $reviewerRole = Role::query()->where('slug', 'journal-reviewer')->firstOrFail();
        $reviewer->roles()->attach($reviewerRole);
        JournalReview::query()->create([
            'journal_article_id' => $assigned->id,
            'reviewer_id' => $reviewer->id,
            'round' => 1,
            'status' => 'invited',
            'assigned_by' => $assigned->created_by,
        ]);

        $this->actingAs($reviewer)
            ->get('/en/control/journal/articles/'.$unassigned->id)
            ->assertNotFound();
    }

    public function test_public_submission_is_private_encrypted_and_fingerprinted(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');

        $response = $this->post('/en/journal/submit', $this->validSubmissionPayload());

        $response->assertRedirect('/en/journal/submission-confirmation')->assertSessionHas('journal_submission_receipt');
        $submission = JournalSubmission::query()->firstOrFail();
        $this->assertSame('author@example.test', $submission->author_email);
        $this->assertNotSame('author@example.test', DB::table('journal_submissions')->value('author_email'));
        $this->assertSame(64, strlen($submission->file_sha256));
        Storage::disk('local')->assertExists($submission->manuscript_path);
        $this->assertDatabaseMissing('journal_articles', ['slug' => Str::slug($submission->title)]);
        $this->assertDatabaseHas('journal_notification_outbox', [
            'event' => 'submission_received',
            'status' => 'pending',
            'subject_type' => $submission->getMorphClass(),
            'subject_id' => $submission->id,
        ]);
    }

    public function test_verified_author_submission_is_linked_to_their_account_automatically(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        $author = User::factory()->create([
            'email' => 'author@example.test',
            'status' => 'active',
            'must_change_password' => false,
        ]);

        $this->actingAs($author)->post('/en/journal/submit', $this->validSubmissionPayload())
            ->assertRedirect('/en/journal/submission-confirmation');

        $submission = JournalSubmission::query()->firstOrFail();
        $this->assertDatabaseHas('journal_submission_accounts', [
            'journal_submission_id' => $submission->id,
            'user_id' => $author->id,
            'link_method' => 'authenticated_submission',
        ]);
        $this->actingAs($author)->get('/en/account/journal')
            ->assertOk()
            ->assertSee('Controlled sensory manuscript');
    }

    public function test_verified_author_can_claim_an_existing_submission_with_matching_receipt(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        $this->post('/en/journal/submit', $this->validSubmissionPayload())->assertRedirect();
        $receipt = session('journal_submission_receipt');
        $submission = JournalSubmission::query()->firstOrFail();
        $author = User::factory()->create([
            'email' => 'author@example.test',
            'status' => 'active',
            'must_change_password' => false,
        ]);

        $this->actingAs($author)->post('/en/account/journal/claims', [
            'submission_code' => $receipt['code'],
            'tracking_token' => $receipt['token'],
        ])->assertRedirect('/en/account/journal/submissions/'.$submission->id);

        $this->assertDatabaseHas('journal_submission_accounts', [
            'journal_submission_id' => $submission->id,
            'user_id' => $author->id,
            'link_method' => 'tracking_claim',
        ]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'journal.submission.account_linked']);
    }

    public function test_receipt_cannot_be_claimed_by_an_account_with_a_different_email(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        $this->post('/en/journal/submit', $this->validSubmissionPayload());
        $receipt = session('journal_submission_receipt');
        $intruder = User::factory()->create([
            'email' => 'intruder@example.test',
            'status' => 'active',
            'must_change_password' => false,
        ]);

        $this->actingAs($intruder)->post('/en/account/journal/claims', [
            'submission_code' => $receipt['code'],
            'tracking_token' => $receipt['token'],
        ])->assertNotFound();

        $this->assertDatabaseCount('journal_submission_accounts', 0);
    }

    public function test_account_cannot_open_another_authors_submission_workspace(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        $owner = User::factory()->create([
            'email' => 'author@example.test',
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $this->actingAs($owner)->post('/en/journal/submit', $this->validSubmissionPayload());
        $submission = JournalSubmission::query()->firstOrFail();
        $intruder = User::factory()->create([
            'email' => 'intruder@example.test',
            'status' => 'active',
            'must_change_password' => false,
        ]);

        $this->actingAs($intruder)->get('/en/account/journal/submissions/'.$submission->id)
            ->assertNotFound();
    }

    public function test_reviewer_dashboard_lists_only_the_signed_in_reviewers_assignments(): void
    {
        $assigned = $this->createArticle('peer_reviewed_research', 'under_review', 'Assigned dashboard record');
        $other = $this->createArticle('peer_reviewed_research', 'under_review', 'Other reviewer record');
        $reviewerRole = Role::query()->where('slug', 'journal-reviewer')->firstOrFail();
        $reviewer = User::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $reviewer->roles()->attach($reviewerRole);
        $otherReviewer = User::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $otherReviewer->roles()->attach($reviewerRole);
        foreach ([[$assigned, $reviewer], [$other, $otherReviewer]] as [$article, $assignee]) {
            JournalReview::query()->create([
                'journal_article_id' => $article->id,
                'reviewer_id' => $assignee->id,
                'round' => 1,
                'status' => 'invited',
                'assigned_by' => $article->created_by,
            ]);
        }

        $this->actingAs($reviewer)->get('/en/control/journal/reviews')
            ->assertOk()
            ->assertSee('Assigned dashboard record')
            ->assertDontSee('Other reviewer record');
    }

    public function test_public_research_intake_rejects_professional_articles(): void
    {
        $this->enablePublicLaunch();
        Storage::fake('local');
        $payload = $this->validSubmissionPayload();
        $payload['type'] = 'professional_article';

        $this->post('/en/journal/submit', $payload)
            ->assertSessionHasErrors('type');

        $this->assertDatabaseCount('journal_submissions', 0);
    }

    public function test_submission_tracking_requires_the_private_token(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        $response = $this->post('/en/journal/submit', $this->validSubmissionPayload());
        $receipt = session('journal_submission_receipt');

        $this->post('/en/journal/track-submission', [
            'submission_code' => $receipt['code'],
            'tracking_token' => str_repeat('x', 64),
        ])->assertOk()->assertSee('do not match');

        $this->post('/en/journal/track-submission', [
            'submission_code' => $receipt['code'],
            'tracking_token' => $receipt['token'],
        ])->assertOk()->assertSee('Controlled sensory manuscript')->assertSee('Received');
    }

    public function test_editor_can_convert_a_screened_submission_into_a_draft_record(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        $this->post('/en/journal/submit', $this->validSubmissionPayload());
        $submission = JournalSubmission::query()->firstOrFail();
        $editor = $this->superAdmin();

        $this->actingAs($editor)->post('/en/control/journal/submissions/'.$submission->id.'/convert')
            ->assertRedirect();

        $submission->refresh();
        $this->assertSame('converted', $submission->status);
        $this->assertNotNull($submission->converted_article_id);
        $this->assertDatabaseHas('journal_articles', [
            'id' => $submission->converted_article_id,
            'status' => 'draft',
            'type' => 'peer_reviewed_research',
        ]);
    }

    public function test_anonymous_public_access_returns_404_before_explicit_launch(): void
    {
        $this->get('/en/journal')->assertNotFound();
        $this->get('/en/journal/submit')->assertNotFound();
    }

    public function test_launch_remains_blocked_when_mandatory_real_world_checks_are_missing(): void
    {
        $editor = $this->superAdmin();

        $this->actingAs($editor)->post('/en/control/journal/operations/public-launch')
            ->assertSessionHasErrors('launch');

        $this->assertFalse(Journal::query()->firstOrFail()->isPubliclyLaunched());
    }

    public function test_authorised_launch_succeeds_only_after_every_preflight_check_passes(): void
    {
        $this->installIntegrityKeys();
        config(['mail.default' => 'smtp', 'mail.from.address' => 'journal@iuoamc.pro']);
        File::ensureDirectoryExists((string) config('filesystems.disks.local.root'));
        $editor = $this->superAdmin();
        $this->createArticle('professional_article', 'published', 'Inaugural professional record');
        $journal = Journal::query()->firstOrFail();
        foreach (['editor_in_chief', 'managing_editor', 'section_editor'] as $position => $role) {
            JournalEditorialMember::query()->create([
                'record_uuid' => (string) Str::uuid(),
                'journal_id' => $journal->id,
                'name' => 'Consented Editor '.($position + 1),
                'role' => $role,
                'status' => 'active',
                'sort_order' => $position + 1,
                'consented_at' => now(),
                'created_by' => $editor->id,
                'updated_by' => $editor->id,
            ]);
        }
        $journal->update(['settings' => array_merge($journal->settings ?? [], [
            'contact_email' => 'journal@iuoamc.pro',
            'publication_frequency' => 'continuous',
            'fee_policy' => 'no_fees',
            'backup_verified_at' => now()->toIso8601String(),
            'backup_reference' => 'restore-test-2026-09-11',
            'public_launch_enabled' => false,
        ])]);

        $this->actingAs($editor)->post('/en/control/journal/operations/public-launch')
            ->assertRedirect();

        $this->assertTrue(Journal::query()->firstOrFail()->isPubliclyLaunched());
        $this->assertDatabaseHas('audit_logs', ['event' => 'journal.operations.launched']);
    }

    public function test_empty_issue_cannot_be_published(): void
    {
        $editor = $this->superAdmin();
        $journal = Journal::query()->firstOrFail();
        $issue = JournalIssue::query()->create([
            'journal_id' => $journal->id,
            'volume' => 1,
            'number' => 1,
            'slug' => 'empty-inaugural-issue',
            'title' => ['ar' => 'عدد فارغ', 'en' => 'Empty issue', 'fr' => 'Numéro vide'],
            'status' => 'draft',
            'created_by' => $editor->id,
            'updated_by' => $editor->id,
        ]);

        $this->actingAs($editor)->post('/en/control/journal/issues/'.$issue->id.'/publish')
            ->assertSessionHasErrors('issue');

        $this->assertSame('draft', $issue->fresh()->status);
    }

    public function test_active_editorial_appointment_requires_recorded_consent(): void
    {
        $editor = $this->superAdmin();

        $this->actingAs($editor)->post('/en/control/journal/editorial-members', [
            'name' => 'Verified Editor',
            'role' => 'editor_in_chief',
            'status' => 'active',
            'sort_order' => 1,
        ])->assertSessionHasErrors('consent_confirmed');

        $this->assertDatabaseCount('journal_editorial_members', 0);
    }

    public function test_consented_editorial_appointment_is_published_without_private_drafts(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        $editor = $this->superAdmin();
        $payload = [
            'name' => 'Verified Editor',
            'role' => 'editor_in_chief',
            'status' => 'active',
            'sort_order' => 1,
            'affiliation_en' => 'Verified Culinary Institute',
            'consent_confirmed' => '1',
        ];

        $this->actingAs($editor)->post('/en/control/journal/editorial-members', $payload)->assertRedirect();
        JournalEditorialMember::query()->create([
            'record_uuid' => (string) Str::uuid(),
            'journal_id' => Journal::query()->firstOrFail()->id,
            'name' => 'Private Draft Name',
            'role' => 'section_editor',
            'status' => 'draft',
            'sort_order' => 2,
            'created_by' => $editor->id,
            'updated_by' => $editor->id,
        ]);

        $this->get('/en/journal/editorial-governance')
            ->assertOk()
            ->assertSee('Verified Editor')
            ->assertSee('Verified Culinary Institute')
            ->assertDontSee('Private Draft Name');
    }

    public function test_notification_outbox_dispatches_mail_and_seals_delivery_state(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        Mail::fake();
        $this->post('/en/journal/submit', $this->validSubmissionPayload());

        $result = app(JournalNotificationService::class)->dispatchPending();

        $this->assertSame(['sent' => 1, 'failed' => 0], $result);
        Mail::assertSent(JournalWorkflowMail::class, fn (JournalWorkflowMail $mail): bool => $mail->outbox->event === 'submission_received');
        $this->assertSame('sent', JournalNotificationOutbox::query()->firstOrFail()->status);
    }

    public function test_author_facing_rejection_is_permanent_and_queued_for_delivery(): void
    {
        $this->installIntegrityKeys();
        $article = $this->createArticle('peer_reviewed_research', 'under_review', 'Rejected research');
        $article->authors->first()->update(['email' => 'author@research.org']);
        $editor = $this->superAdmin();

        $rejected = app(JournalWorkflow::class)->transition($editor, $article->id, $article->lock_version, 'reject', 'The methods do not support the stated conclusion.');

        $this->assertSame('rejected', $rejected->status);
        $this->assertDatabaseHas('journal_editorial_decisions', ['journal_article_id' => $article->id, 'decision' => 'rejected']);
        $this->assertDatabaseHas('journal_notification_outbox', ['event' => 'article_rejected', 'status' => 'pending']);
    }

    public function test_editor_can_verify_wicp_registration_and_final_pdf_before_publication(): void
    {
        Storage::fake('local');
        $article = $this->createArticle('peer_reviewed_research', 'ready_to_publish', 'WICP protected research');
        $editor = $this->superAdmin();
        $pdf = UploadedFile::fake()->createWithContent('final.pdf', "%PDF-1.4\nverified publication");

        $this->actingAs($editor)->post('/en/control/journal/articles/'.$article->id.'/publication-assets', [
            'publication_pdf' => $pdf,
            'doi' => '10.5555/mcij.verified.7788',
            'wicp_registration_number' => 'WICP-EXTERNAL-2026-7788',
            'wicp_registered_at' => '2026-09-11',
            'wicp_verification_url' => 'https://example.com/wicp/WICP-EXTERNAL-2026-7788',
            'wicp_verified' => '1',
        ])->assertRedirect();

        $article->refresh();
        $this->assertSame('10.5555/mcij.verified.7788', $article->doi);
        $this->assertSame('WICP-EXTERNAL-2026-7788', $article->wicp_registration_number);
        $this->assertSame(64, strlen((string) $article->pdf_sha256));
        $this->assertNotNull($article->wicp_verified_at);
        Storage::disk('local')->assertExists($article->pdf_path);
        $this->assertDatabaseHas('audit_logs', ['event' => 'journal.article.publication_assets_verified']);
    }

    public function test_public_reader_paginates_long_research_and_downloads_verified_pdf(): void
    {
        Storage::fake('local');
        $this->enablePublicLaunch();
        $article = $this->createArticle('peer_reviewed_research', 'published', 'Long verified research');
        $longBody = collect(range(1, 80))->map(fn (int $number): string => 'Section '.$number.' '.str_repeat('controlled sensory evidence ', 24))->join("\n\n");
        DB::table('journal_article_translations')->where('journal_article_id', $article->id)->where('locale', 'en')->update(['body' => $longBody]);

        $this->get('/en/journal/articles/'.$article->slug.'?page=2')
            ->assertOk()
            ->assertSee('Page 2 of')
            ->assertSee('data-ai-panel', false)
            ->assertSee(route('public.ai.ask', ['locale' => 'en']), false);

        $this->get('/en/journal/articles/'.$article->slug.'/pdf')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertSame(1, $article->fresh()->pdf_downloads_count);
    }

    public function test_public_wicp_registry_links_the_external_number_to_the_immutable_record(): void
    {
        Storage::fake('local');
        $this->enablePublicLaunch();
        $article = $this->createArticle('professional_article', 'published', 'Registered professional article');

        $this->get('/en/journal/registry/wicp/'.$article->wicp_registration_number)
            ->assertOk()
            ->assertSee($article->wicp_registration_number)
            ->assertSee($article->pdf_sha256)
            ->assertSee($article->version_of_record_hash);
    }

    public function test_new_article_receives_an_editable_wicp_test_placeholder(): void
    {
        $journal = Journal::query()->firstOrFail();
        $editor = $this->superAdmin();
        $uuid = (string) Str::uuid();

        $article = JournalArticle::query()->create([
            'record_uuid' => $uuid,
            'journal_id' => $journal->id,
            'article_code' => 'PLACEHOLDER-'.Str::upper(Str::random(8)),
            'slug' => 'placeholder-'.Str::lower(Str::random(8)),
            'type' => 'professional_article',
            'status' => 'draft',
            'primary_locale' => 'en',
            'license' => 'all-rights-reserved',
            'created_by' => $editor->id,
            'updated_by' => $editor->id,
        ]);

        $this->assertStringStartsWith(JournalArticle::WICP_TEST_PREFIX, $article->wicp_registration_number);
        $this->assertNull($article->wicp_verified_at);
        $this->assertFalse($article->hasVerifiedWicpRegistration());
    }

    public function test_published_article_exposes_machine_readable_citations_and_jats(): void
    {
        $this->enablePublicLaunch();
        $article = $this->createArticle('peer_reviewed_research', 'published', 'Interoperable Culinary Research');

        $this->get('/en/journal/articles/'.$article->slug.'/citation/bibtex')
            ->assertOk()
            ->assertHeader('content-type', 'application/x-bibtex; charset=UTF-8')
            ->assertSee('@article')
            ->assertSee('Interoperable Culinary Research');
        $this->get('/en/journal/articles/'.$article->slug.'/citation/ris')
            ->assertOk()
            ->assertSee('TY  - JOUR')
            ->assertSee('ER  -');
        $this->get('/en/journal/articles/'.$article->slug.'/jats.xml')
            ->assertOk()
            ->assertHeader('content-type', 'application/xml; charset=UTF-8')
            ->assertSee('<article', false)
            ->assertSee('<article-title>Interoperable Culinary Research</article-title>', false);

        $article->refresh();
        $this->assertSame(2, $article->citation_downloads_count);
        $this->assertSame(1, $article->jats_downloads_count);
    }

    public function test_oai_pmh_identifies_repository_and_lists_only_published_records(): void
    {
        $this->enablePublicLaunch();
        $published = $this->createArticle('peer_reviewed_research', 'published', 'Discoverable Culinary Research');
        $draft = $this->createArticle('peer_reviewed_research', 'draft', 'Private Manuscript');

        $this->get('/journal/oai?verb=Identify')
            ->assertOk()
            ->assertSee('<protocolVersion>2.0</protocolVersion>', false)
            ->assertSee('Master Chefs International Journal');
        $this->get('/journal/oai?verb=ListRecords&metadataPrefix=oai_dc')
            ->assertOk()
            ->assertSee($published->article_code)
            ->assertSee('Discoverable Culinary Research')
            ->assertDontSee($draft->article_code)
            ->assertDontSee('Private Manuscript');
    }

    public function test_oai_pmh_filters_records_and_rejects_invalid_dates(): void
    {
        $this->enablePublicLaunch();
        $article = $this->createArticle('peer_reviewed_research', 'published', 'Filtered Culinary Research');
        $section = JournalSection::query()->where('slug', 'sensory-science')->firstOrFail();
        $article->sections()->attach($section);

        $this->get('/journal/oai?verb=ListRecords&metadataPrefix=oai_dc&set=sensory-science&from='.now()->subDay()->toDateString())
            ->assertOk()
            ->assertSee($article->article_code);
        $this->get('/journal/oai?verb=ListRecords&metadataPrefix=oai_dc&from=invalid-date')
            ->assertOk()
            ->assertSee('badArgument');
    }

    public function test_oai_pmh_continues_large_harvests_with_an_opaque_resumption_token(): void
    {
        $this->enablePublicLaunch();
        $first = $this->createArticle('peer_reviewed_research', 'published', 'Harvest Record 1');
        for ($number = 2; $number <= 26; $number++) {
            $article = JournalArticle::query()->create([
                'record_uuid' => (string) Str::uuid(),
                'journal_id' => $first->journal_id,
                'journal_issue_id' => $first->journal_issue_id,
                'article_code' => 'HARVEST-'.$number,
                'slug' => 'harvest-record-'.$number,
                'type' => 'peer_reviewed_research',
                'status' => 'draft',
                'primary_locale' => 'en',
                'license' => 'all-rights-reserved',
                'published_at' => now(),
                'created_by' => $first->created_by,
                'updated_by' => $first->updated_by,
            ]);
            $article->translations()->create([
                'locale' => 'en',
                'title' => 'Harvest Record '.$number,
                'abstract' => 'A record used to verify paginated scholarly harvesting.',
                'body' => 'Controlled content.',
                'keywords' => ['harvest'],
                'references' => [],
            ]);
            $article->update(['status' => 'published', 'published_at' => now()]);
        }

        $firstPage = $this->get('/journal/oai?verb=ListIdentifiers&metadataPrefix=oai_dc')->assertOk();
        $this->assertSame(1, preg_match('/<resumptionToken[^>]*>([^<]+)<\/resumptionToken>/', $firstPage->getContent(), $matches));
        $secondPage = $this->get('/journal/oai?verb=ListIdentifiers&resumptionToken='.urlencode($matches[1]));

        $secondPage->assertOk()->assertSee('HARVEST-26')->assertDontSee($first->article_code);
    }

    public function test_author_can_upload_an_immutable_revision_only_after_revision_request(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        $journal = Journal::query()->firstOrFail();
        $journal->update(['settings' => array_merge($journal->settings ?? [], ['contact_email' => 'info@iuoamc.uk'])]);
        Storage::fake('local');
        $this->post('/en/journal/submit', $this->validSubmissionPayload())->assertRedirect();
        $receipt = session('journal_submission_receipt');
        $submission = JournalSubmission::query()->firstOrFail();
        $editor = $this->superAdmin();
        $this->actingAs($editor)->post('/en/control/journal/submissions/'.$submission->id.'/convert')->assertRedirect();
        $article = $submission->fresh()->convertedArticle;
        foreach (['submit', 'screen', 'request_revision'] as $action) {
            $article = app(JournalWorkflow::class)->transition($editor, $article->id, $article->lock_version, $action, 'Revision requested for testing.');
        }

        $this->post('/en/journal/track-submission/revisions', [
            'submission_code' => $receipt['code'],
            'tracking_token' => $receipt['token'],
            'manuscript' => UploadedFile::fake()->create('revision.pdf', 120, 'application/pdf'),
            'response_letter' => UploadedFile::fake()->create('response.pdf', 30, 'application/pdf'),
            'author_note' => 'Every reviewer point has been addressed.',
        ])->assertRedirect('/en/journal/track-submission');

        $revision = JournalSubmissionRevision::query()->firstOrFail();
        $this->assertSame(1, $revision->revision_number);
        $this->assertSame(64, strlen($revision->file_sha256));
        Storage::disk('local')->assertExists($revision->manuscript_path);
        Storage::disk('local')->assertExists($revision->response_letter_path);
        $this->assertDatabaseHas('journal_notification_outbox', ['event' => 'revision_received', 'status' => 'pending']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'journal.submission.revision_received']);
    }

    public function test_reports_on_a_previous_manuscript_cannot_authorise_acceptance_of_a_revision(): void
    {
        $this->freezeTime();
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        $this->post('/en/journal/submit', $this->validSubmissionPayload())->assertRedirect();
        $receipt = session('journal_submission_receipt');
        $submission = JournalSubmission::query()->firstOrFail();
        $editor = $this->superAdmin();
        $this->actingAs($editor)->post('/en/control/journal/submissions/'.$submission->id.'/convert')->assertRedirect();
        $article = $submission->fresh()->convertedArticle;
        $workflow = app(JournalWorkflow::class);
        foreach (['submit', 'screen', 'send_review'] as $action) {
            $article = $workflow->transition($editor, $article->id, $article->lock_version, $action);
        }
        $this->completedReview($article, $editor);
        $this->completedReview($article, $editor);
        $article = $workflow->transition($editor, $article->id, $article->lock_version, 'request_revision');
        $this->travel(1)->day();
        $this->post('/en/journal/track-submission/revisions', [
            'submission_code' => $receipt['code'],
            'tracking_token' => $receipt['token'],
            'manuscript' => UploadedFile::fake()->create('revision.pdf', 120, 'application/pdf'),
            'response_letter' => UploadedFile::fake()->create('response.pdf', 30, 'application/pdf'),
            'author_note' => 'The manuscript has been revised.',
        ])->assertRedirect('/en/journal/track-submission');
        $this->assertDatabaseCount('journal_submission_revisions', 1);
        $article = $workflow->transition($editor, $article->id, $article->lock_version, 'resubmit');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(trans('journal.errors.research_review_required', ['count' => 2]));
        $workflow->transition($editor, $article->id, $article->lock_version, 'accept');
    }

    public function test_linked_author_can_upload_a_revision_without_reentering_the_tracking_token(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        $author = User::factory()->create([
            'email' => 'author@example.test',
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $this->actingAs($author)->post('/en/journal/submit', $this->validSubmissionPayload());
        $submission = JournalSubmission::query()->firstOrFail();
        $editor = $this->superAdmin();
        $this->actingAs($editor)->post('/en/control/journal/submissions/'.$submission->id.'/convert')->assertRedirect();
        $article = $submission->fresh()->convertedArticle;
        foreach (['submit', 'screen', 'request_revision'] as $action) {
            $article = app(JournalWorkflow::class)->transition($editor, $article->id, $article->lock_version, $action, 'Revision requested through the account portal.');
        }

        $this->actingAs($author)->post('/en/account/journal/submissions/'.$submission->id.'/revisions', [
            'manuscript' => UploadedFile::fake()->create('account-revision.pdf', 120, 'application/pdf'),
            'author_note' => 'Revision uploaded from the verified account.',
        ])->assertRedirect();

        $revision = JournalSubmissionRevision::query()->firstOrFail();
        $this->assertSame(1, $revision->revision_number);
        Storage::disk('local')->assertExists($revision->manuscript_path);
        $this->assertDatabaseHas('audit_logs', ['event' => 'journal.submission.revision_received']);
    }

    public function test_invalid_tracking_token_cannot_upload_a_revision(): void
    {
        $this->installIntegrityKeys();
        $this->enablePublicLaunch();
        Storage::fake('local');
        $this->post('/en/journal/submit', $this->validSubmissionPayload());
        $submission = JournalSubmission::query()->firstOrFail();

        $this->post('/en/journal/track-submission/revisions', [
            'submission_code' => $submission->submission_code,
            'tracking_token' => str_repeat('x', 64),
            'manuscript' => UploadedFile::fake()->create('revision.pdf', 120, 'application/pdf'),
        ])->assertNotFound();

        $this->assertDatabaseCount('journal_submission_revisions', 0);
    }

    public function test_due_review_reminder_is_queued_once_per_day(): void
    {
        $this->installIntegrityKeys();
        $article = $this->createArticle('peer_reviewed_research', 'under_review', 'Reminder Research');
        $reviewer = User::factory()->create(['status' => 'active', 'must_change_password' => false, 'preferred_locale' => 'en']);
        $review = JournalReview::query()->create([
            'journal_article_id' => $article->id,
            'reviewer_id' => $reviewer->id,
            'round' => 1,
            'status' => 'in_progress',
            'due_at' => now()->addDays(2),
            'assigned_by' => $this->superAdmin()->id,
        ]);

        $this->artisan('journal:queue-review-reminders --days=3')->assertSuccessful();
        $this->artisan('journal:queue-review-reminders --days=3')->assertSuccessful();

        $this->assertSame(1, $review->fresh()->reminder_count);
        $this->assertDatabaseCount('journal_notification_outbox', 1);
        $this->assertDatabaseHas('journal_notification_outbox', ['event' => 'review_reminder']);
    }

    public function test_public_article_view_metric_counts_once_per_session_and_day(): void
    {
        $this->enablePublicLaunch();
        $article = $this->createArticle('professional_article', 'published', 'Measured Professional Article');

        $this->get('/en/journal/articles/'.$article->slug)->assertOk();
        $this->get('/en/journal/articles/'.$article->slug)->assertOk();

        $this->assertSame(1, $article->fresh()->html_views_count);
    }

    public function test_invited_reviewer_must_accept_before_submitting_review(): void
    {
        $article = $this->createArticle('peer_reviewed_research', 'under_review', 'Controlled Reviewer Response');
        $reviewer = User::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $reviewer->roles()->attach(Role::query()->where('slug', 'journal-reviewer')->firstOrFail());
        $review = JournalReview::query()->create([
            'journal_article_id' => $article->id,
            'reviewer_id' => $reviewer->id,
            'round' => 1,
            'status' => 'invited',
            'due_at' => now()->addDays(14),
            'assigned_by' => $this->superAdmin()->id,
        ]);

        $this->actingAs($reviewer)->put('/en/control/journal/reviews/'.$review->id, [
            'recommendation' => 'accept',
            'author_comments' => 'A complete review.',
        ])->assertConflict();
        $this->actingAs($reviewer)->from('/en/control/journal/articles/'.$article->id)->post('/en/control/journal/reviews/'.$review->id.'/response', [
            'response' => 'accept',
        ])->assertSessionHasErrors('independence_confirmed');
        $this->actingAs($reviewer)->post('/en/control/journal/reviews/'.$review->id.'/response', [
            'response' => 'accept',
            'independence_confirmed' => '1',
        ])->assertRedirect();

        $this->assertSame('in_progress', $review->fresh()->status);
        $this->assertNotNull($review->fresh()->responded_at);
        $this->assertNotNull($review->fresh()->independence_confirmed_at);
    }

    public function test_submission_preserves_multiple_authors_and_credit_roles_through_conversion(): void
    {
        Storage::fake('local');
        $this->enablePublicLaunch();
        $payload = $this->validSubmissionPayload() + [
            'author_latin_name' => 'Submission Author',
            'author_affiliation_ror' => 'https://ror.org/03yrm5c26',
            'author_contribution_roles' => ['conceptualization', 'writing_original_draft'],
            'coauthors' => [[
                'name' => 'Second Researcher',
                'latin_name' => 'Second Researcher',
                'email' => 'second@example.test',
                'affiliation_name' => 'Culinary Science Laboratory',
                'affiliation_ror' => 'https://ror.org/02mhbdp94',
                'orcid' => '0000-0001-5109-3700',
                'country_code' => 'FR',
                'contribution_roles' => ['methodology', 'formal_analysis'],
            ]],
        ];

        $this->post('/en/journal/submit', $payload)->assertRedirect();
        $submission = JournalSubmission::query()->firstOrFail();
        $this->assertCount(2, $submission->contributors);
        $this->assertNotSame('second@example.test', DB::table('journal_submission_contributors')->where('position', 2)->value('email'));

        $editor = $this->superAdmin();
        $this->actingAs($editor)->post('/en/control/journal/submissions/'.$submission->id.'/convert')->assertRedirect();
        $article = $submission->fresh()->convertedArticle()->with('authors')->firstOrFail();

        $this->assertCount(2, $article->authors);
        $this->assertSame('Second Researcher', $article->authors->get(1)->name);
        $this->assertSame(2, $article->authors->get(1)->pivot->position);
        $this->assertSame(['methodology', 'formal_analysis'], json_decode($article->authors->get(1)->pivot->contribution_roles, true));
    }

    public function test_reviewer_can_declare_a_conflict_and_is_blocked_from_reviewing(): void
    {
        $article = $this->createArticle('peer_reviewed_research', 'under_review', 'Conflict Declaration Record');
        $reviewer = User::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $reviewer->roles()->attach(Role::query()->where('slug', 'journal-reviewer')->firstOrFail());
        $review = JournalReview::query()->create([
            'journal_article_id' => $article->id, 'reviewer_id' => $reviewer->id, 'round' => 1,
            'status' => 'invited', 'assigned_by' => $this->superAdmin()->id,
        ]);

        $this->actingAs($reviewer)->post('/en/control/journal/reviews/'.$review->id.'/response', [
            'response' => 'declare_conflict',
            'conflict_statement' => 'A recent direct collaboration prevents independent review.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $review->refresh();
        $this->assertSame('conflict_declared', $review->status);
        $this->assertSame('declared', $review->conflict_status);
        $this->assertNotSame('A recent direct collaboration prevents independent review.', DB::table('journal_reviews')->where('id', $review->id)->value('conflict_statement'));
        $this->actingAs($reviewer)->put('/en/control/journal/reviews/'.$review->id, [
            'recommendation' => 'accept', 'author_comments' => 'Should not be stored.',
        ])->assertConflict();
    }

    public function test_private_editorial_correspondence_is_owned_encrypted_and_blinds_editor_identity(): void
    {
        Storage::fake('local');
        $this->enablePublicLaunch();
        $author = User::factory()->create([
            'email' => 'author@example.test', 'email_verified_at' => now(),
            'status' => 'active', 'must_change_password' => false,
        ]);
        $this->actingAs($author)->post('/en/journal/submit', $this->validSubmissionPayload())->assertRedirect();
        $submission = JournalSubmission::query()->firstOrFail();

        $this->actingAs($author)->post('/en/account/journal/submissions/'.$submission->id.'/messages', [
            'body' => 'Please confirm receipt of the supplementary data.',
        ])->assertRedirect();
        $editor = $this->superAdmin();
        $this->actingAs($editor)->post('/en/control/journal/submissions/'.$submission->id.'/messages', [
            'body' => 'The editorial office confirms secure receipt.',
        ])->assertRedirect();

        $this->assertDatabaseCount('journal_editorial_messages', 2);
        $this->assertNotSame('Please confirm receipt of the supplementary data.', DB::table('journal_editorial_messages')->oldest('id')->value('body'));
        $this->actingAs($author)->get('/en/account/journal/submissions/'.$submission->id)
            ->assertOk()
            ->assertSee('The editorial office confirms secure receipt.')
            ->assertSee('Editorial office')
            ->assertDontSee($editor->name);
        $this->assertDatabaseHas('audit_logs', ['event' => 'journal.correspondence.author_message_sent']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'journal.correspondence.editor_message_sent']);
    }

    public function test_crossref_deposit_uses_configured_credentials_and_seals_production_state(): void
    {
        $this->enablePublicLaunch();
        $article = $this->createArticle('peer_reviewed_research', 'published', 'Crossref Culinary Record');
        DB::table('journal_articles')->where('id', $article->id)->update(['doi' => '10.5555/mcij.test.1']);
        $article->refresh();
        config([
            'services.crossref.username' => 'member-user',
            'services.crossref.password' => 'member-secret',
            'services.crossref.depositor_name' => 'MCIJ Editorial Office',
            'services.crossref.depositor_email' => 'info@iuoamc.uk',
            'services.crossref.endpoint' => 'https://doi.crossref.test/servlet/deposit',
        ]);
        Http::preventStrayRequests();
        Http::fake(['doi.crossref.test/*' => Http::response('SUCCESS', 200)]);

        $result = app(JournalCrossrefClient::class)->deposit($article);

        $this->assertSame('MCIJ-'.$article->article_code.'-V1', $result['deposit_id']);
        $this->assertNotNull($article->fresh()->crossref_deposited_at);
        Http::assertSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), 'https://doi.crossref.test/servlet/deposit'));
    }

    public function test_wicp_test_placeholder_can_never_authorise_publication(): void
    {
        $this->installIntegrityKeys();
        $article = $this->createArticle('professional_article', 'draft', 'Blocked placeholder article');
        $article->update([
            'wicp_registration_number' => JournalArticle::WICP_TEST_PREFIX.Str::upper(Str::random(12)),
            'wicp_verified_at' => now(),
        ]);

        $this->expectException(ValidationException::class);
        app(JournalWorkflow::class)->transition(
            $this->superAdmin(),
            $article->id,
            $article->lock_version,
            'publish_professional'
        );
    }

    private function completedReview(JournalArticle $article, User $editor, ?User $reviewer = null, array $overrides = []): JournalReview
    {
        $reviewer ??= User::factory()->create(['status' => 'active', 'must_change_password' => false]);

        return $article->reviews()->create(array_merge([
            'reviewer_id' => $reviewer->id,
            'round' => 1,
            'status' => 'submitted',
            'recommendation' => 'accept',
            'author_comments' => 'Independent review completed.',
            'conflict_status' => 'none',
            'responded_at' => now()->subDay(),
            'independence_confirmed_at' => now()->subDay(),
            'submitted_at' => now(),
            'assigned_by' => $editor->id,
        ], $overrides));
    }

    public function test_journal_guide_follows_the_fee_policy_and_language_across_the_archive(): void
    {
        $this->enablePublicLaunch();
        $journal = Journal::query()->firstOrFail();
        $journal->update(['settings' => array_merge($journal->settings, [
            'fee_policy' => 'no_fees', 'minimum_peer_reviews' => 3, 'publication_frequency' => 'continuous',
        ])]);
        $article = $this->createArticle('professional_article', 'published', 'Professional practice');
        foreach (['ar', 'en', 'fr'] as $locale) {
            foreach (['', '/issues', '/issues/'.$article->issue->slug, '/submit'] as $path) {
                $response = $this->get('/'.$locale.'/journal'.$path)
                    ->assertOk()
                    ->assertSeeText(trans('journal_archive.guide', [], $locale))
                    ->assertSeeText(trans('journal_archive.payment', [], $locale))
                    ->assertSeeText(trans('journal_archive.screening', ['count' => 3], $locale))
                    ->assertSee('/'.$locale.'/journal/policies')
                    ->assertDontSee('journal_archive.');
                if ($path === '/submit') {
                    $response->assertSee('value="'.$locale.'" selected', false);
                }
            }
        }

        $journal->update(['settings' => array_merge($journal->settings, ['fee_policy' => 'fees_apply'])]);
        $this->get('/en/journal/submit')->assertOk()
            ->assertDontSeeText(trans('journal_archive.payment', [], 'en'))
            ->assertSeeText(trans('journal.fee_policies.fees_apply', [], 'en'));
    }

    public function test_research_dashboard_excludes_unpublished_retracted_and_professional_content(): void
    {
        $research = $this->createArticle('peer_reviewed_research', 'published', 'Published research');
        $research->update(['crossref_deposited_at' => now()]);
        $this->createArticle('professional_article', 'published', 'A professional article');
        $this->createArticle('peer_reviewed_research', 'draft', 'Draft research');
        $this->createArticle('peer_reviewed_research', 'published', 'Withdrawn research')
            ->update(['status' => 'retracted', 'retracted_at' => now()]);
        $this->createArticle('peer_reviewed_research', 'published', 'Hidden issue', 'draft');
        $this->createArticle('peer_reviewed_research', 'published', '   ');

        $this->actingAs($this->superAdmin())->get('/en/control/journal/operations')
            ->assertOk()
            ->assertViewHas('researchMetrics', ['papers' => 2, 'issues' => 2, 'english' => 1, 'deposits' => 1])
            ->assertSeeText(trans('journal_archive.metrics_title', [], 'en'))
            ->assertDontSee('journal_archive.');
    }

    private function createArticle(string $type, string $status, string $englishTitle, string $issueStatus = 'published'): JournalArticle
    {
        $journal = Journal::query()->firstOrFail();
        $user = User::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $issue = JournalIssue::query()->create([
            'journal_id' => $journal->id,
            'volume' => JournalIssue::query()->count() + 1,
            'number' => 1,
            'slug' => 'test-issue-'.Str::lower(Str::random(8)),
            'title' => ['ar' => 'عدد اختباري', 'en' => 'Test issue', 'fr' => 'Numéro test'],
            'description' => ['ar' => '', 'en' => '', 'fr' => ''],
            'status' => $issueStatus,
            'published_at' => $issueStatus === 'published' ? now() : null,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        $recordUuid = (string) Str::uuid();
        $pdfContents = '%PDF-1.4\\nIUOAMC controlled publication';
        $pdfHash = hash('sha256', $pdfContents);
        $pdfPath = 'journal/publication-pdfs/'.$recordUuid.'/'.$pdfHash.'.pdf';
        Storage::disk('local')->put($pdfPath, $pdfContents);
        $article = JournalArticle::query()->create([
            'record_uuid' => $recordUuid,
            'journal_id' => $journal->id,
            'journal_issue_id' => $issue->id,
            'article_code' => 'TEST-'.Str::upper(Str::random(10)),
            'slug' => Str::slug($englishTitle).'-'.Str::lower(Str::random(6)),
            'type' => $type,
            'status' => $status === 'published' ? 'ready_to_publish' : $status,
            'primary_locale' => 'ar',
            'license' => 'all-rights-reserved',
            'pdf_path' => $pdfPath,
            'pdf_sha256' => $pdfHash,
            'pdf_size' => strlen($pdfContents),
            'pdf_downloads_count' => 0,
            'wicp_registration_number' => 'WICP-VERIFIED-FIXTURE-'.Str::upper(Str::substr(str_replace('-', '', $recordUuid), 0, 12)),
            'wicp_registered_at' => now()->toDateString(),
            'wicp_verification_url' => 'https://example.com/wicp/'.Str::substr($recordUuid, 0, 8),
            'wicp_verified_at' => now(),
            'published_at' => null,
            'version_of_record' => 0,
            'version_of_record_hash' => null,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        foreach (['ar' => 'بحث تذوق اختباري', 'en' => $englishTitle, 'fr' => 'Recherche de dégustation test'] as $locale => $title) {
            $article->translations()->create([
                'locale' => $locale,
                'title' => $title,
                'abstract' => 'A controlled abstract for the journal publishing test.',
                'body' => 'Controlled scholarly content.',
                'keywords' => ['tasting', 'gastronomy'],
                'references' => ['Reference one'],
            ]);
        }
        $author = JournalAuthor::query()->create([
            'record_uuid' => (string) Str::uuid(),
            'name' => 'Test Author',
            'latin_name' => 'Test Author',
            'orcid' => null,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        $article->authors()->attach($author->id, ['position' => 1, 'is_corresponding' => true]);

        if ($status === 'published') {
            $article->update([
                'status' => 'published',
                'published_at' => now(),
                'version_of_record' => 1,
                'version_of_record_hash' => hash('sha256', $englishTitle),
            ]);
        }

        return $article->fresh(['translations', 'authors', 'issue']);
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $role = Role::query()->firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Administrator', 'is_system' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    /** @return array<string, mixed> */
    private function validSubmissionPayload(): array
    {
        return [
            'type' => 'peer_reviewed_research',
            'primary_locale' => 'en',
            'title' => 'Controlled sensory manuscript',
            'abstract' => 'A complete abstract submitted for confidential editorial screening.',
            'keywords' => 'sensory evaluation, gastronomy',
            'manuscript' => UploadedFile::fake()->create('manuscript.pdf', 120, 'application/pdf'),
            'author_name' => 'Submission Author',
            'author_email' => 'author@example.test',
            'affiliation' => 'Independent Culinary Research Unit',
            'orcid' => '0000-0002-1825-0097',
            'country_code' => 'GB',
            'conflicts' => 'No competing interests declared.',
            'funding' => 'No external funding.',
            'ethics' => 'No human participants were involved.',
            'authorship_confirmed' => '1',
            'originality_confirmed' => '1',
            'privacy_confirmed' => '1',
        ];
    }

    private function installIntegrityKeys(): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        $directory = storage_path('app/secure/integrity');
        File::ensureDirectoryExists($directory);
        File::put($directory.'/ed25519.secret', base64_encode(sodium_crypto_sign_secretkey($keyPair)));
        File::put($directory.'/ed25519.public', base64_encode(sodium_crypto_sign_publickey($keyPair)));
    }

    private function enablePublicLaunch(): void
    {
        $journal = Journal::query()->firstOrFail();
        $journal->update(['settings' => array_merge($journal->settings ?? [], ['public_launch_enabled' => true])]);
    }
}
