<?php

namespace App\Command;

use App\Docs\MeasurementCharts;
use League\CommonMark\Environment\Environment as MarkdownEnvironment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\MarkdownConverter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/**
 * Renders Markdown pages of docs/ as standalone HTML next to their source, with GitHub's heading ids;
 * sdwa5-dsp:number-docs adds the menu. A link to another page rendered in the same run points at its HTML; Mermaid
 * fences are drawn in the browser by Mermaid from a CDN. Routing diagrams fold, see collapseDiagrams(), and the
 * measurements get their graphs from MeasurementCharts.
 */
#[AsCommand('sdwa5-dsp:render-docs', 'Render Markdown pages of docs/ as HTML')]
final class RenderDocsCommand extends Command
{
    public const DEFAULT_PAGES = ['docs/event-runbook.md', 'docs/measurements.md', 'docs/method.md', 'docs/routing.md'];

    private const LOCAL_PAGE = '/^([a-z0-9-]+)\.md(#.*)?$/';

    public function __construct(
        private readonly Environment $twig,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('pages', InputArgument::IS_ARRAY, 'Markdown sources', self::DEFAULT_PAGES);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $sources = array_values(array_map($this->path(...), (array) $input->getArgument('pages')));
        foreach ($sources as $source) {
            if (!is_file($source)) {
                $output->writeln(\sprintf('<error>No such page: %s</error>', $source));

                return Command::FAILURE;
            }
        }

        $names = array_map(static fn (string $source): string => basename($source, '.md'), $sources);
        $converter = self::converter($names);

        foreach ($sources as $source) {
            $markdown = (string) file_get_contents($source);
            $name = basename($source, '.md');
            $body = self::collapseDiagrams($converter->convert($markdown)->getContent());
            if ('measurements' === $name) {
                $body = MeasurementCharts::insert($body);
            }
            [$lead, $rest] = self::lead($body);
            $html = $this->twig->render('report/markdown.html.twig', [
                'name' => $name,
                'title' => preg_match('/^# (.+)$/m', $markdown, $match) ? $match[1] : $name,
                'lead' => $lead,
                'body' => $rest,
                'charts' => str_contains($body, '<figure>'),
                'mermaid' => str_contains($body, 'class="language-mermaid"'),
            ]);
            $out = \dirname($source).'/'.$name.'.html';
            if (false === file_put_contents($out, $html)) {
                throw new \RuntimeException(\sprintf('Cannot write %s.', $out));
            }
            $output->writeln(\sprintf('Wrote %s.', $out));
        }

        return Command::SUCCESS;
    }

    /**
     * Splits the page's leading h1 and the paragraph after it from the rest, so the template sets them in the
     * mint top band like the hand-written pages.
     *
     * @return array{string, string} lead (empty when the page does not start with an h1) and the remaining body
     */
    private static function lead(string $body): array
    {
        if (1 !== preg_match('~^\s*(<h1\b.*?</h1>\s*(?:<p>.*?</p>)?)(.*)$~s', $body, $match)) {
            return ['', $body];
        }

        return [trim($match[1]), ltrim($match[2])];
    }

    /**
     * Folds every routing diagram, a paragraph holding only an <img src="routing/…">, into a <details class="diagram">
     * that links the image to its full-size SVG. The summary is the h4 right before it, whose id moves onto the fold
     * so links keep working, or else the image's alt. Only the first diagram after each h2 or h3, the first view of
     * a rig, starts open, except under the h2 "Earlier rigs". A page without routing diagrams comes back unchanged.
     */
    private static function collapseDiagrams(string $html): string
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, \LIBXML_NOERROR);
        $body = $document->body;
        if (null === $body || null === $body->querySelector('p > img[src^="routing/"]')) {
            return $html;
        }

        $first = true;
        $earlier = false;
        foreach ($document->querySelectorAll('body > *') as $element) {
            if (\in_array($element->localName, ['h2', 'h3'], true)) {
                if ('h2' === $element->localName) {
                    $earlier = 'Earlier rigs' === trim((string) $element->textContent);
                }
                $first = !$earlier;
                continue;
            }
            $image = $element->firstElementChild;
            if ('p' !== $element->localName || 1 !== $element->childElementCount || null === $image
                || 'img' !== $image->localName || !str_starts_with((string) $image->getAttribute('src'), 'routing/')) {
                continue;
            }

            $details = $document->createElement('details');
            $details->setAttribute('class', 'diagram');
            if ($first) {
                $details->setAttribute('open', '');
                $first = false;
            }
            $summary = $document->createElement('summary');
            $heading = $element->previousElementSibling;
            if (null !== $heading && 'h4' === $heading->localName) {
                $summary->textContent = $heading->textContent;
                if ($heading->hasAttribute('id')) {
                    $details->setAttribute('id', (string) $heading->getAttribute('id'));
                }
                $heading->remove();
            } else {
                $summary->textContent = (string) $image->getAttribute('alt');
            }
            $link = $document->createElement('a');
            $link->setAttribute('href', (string) $image->getAttribute('src'));
            $link->setAttribute('target', '_blank');
            $link->setAttribute('rel', 'noopener');
            $link->append($image);
            $details->append($summary, $link);
            $element->replaceWith($details);
        }

        return $body->innerHTML;
    }

    /**
     * @param list<string> $names pages rendered in this run, whose .md links become .html links
     */
    private static function converter(array $names): MarkdownConverter
    {
        $environment = new MarkdownEnvironment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'heading_permalink' => [
                'id_prefix' => '',
                'fragment_prefix' => '',
                'apply_id_to_heading' => true,
                'insert' => 'none',
            ],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());
        $environment->addExtension(new HeadingPermalinkExtension());
        $environment->addEventListener(DocumentParsedEvent::class, static function (DocumentParsedEvent $event) use ($names): void {
            foreach ($event->getDocument()->iterator() as $node) {
                if ($node instanceof Link && preg_match(self::LOCAL_PAGE, $node->getUrl(), $match) && \in_array($match[1], $names, true)) {
                    $node->setUrl($match[1].'.html'.($match[2] ?? ''));
                }
            }
        });

        return new MarkdownConverter($environment);
    }

    private function path(string $path): string
    {
        return str_starts_with($path, '/') ? $path : $this->projectDir.'/'.$path;
    }
}
