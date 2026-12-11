<?php

declare(strict_types=1);

namespace SightPress\Tools\Psalm;

use Psalm\CodeLocation;
use Psalm\Context as PsalmContext;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\SymfonyPsalmPlugin\Twig\Context;
use Psalm\SymfonyPsalmPlugin\Twig\TaintAnalysisVisitor;
use Psalm\SymfonyPsalmPlugin\Twig\TemplateFileAnalyzer;
use Psalm\Type\TaintKind;
use Twig\Error\Error;
use Twig\NodeTraverser;

/**
 * The Symfony plugin's analysis of a Twig template (its TemplateFileAnalyzer, which is final), with the template
 * named the way the modules render it (TwigTemplatesPlugin), and a template the analysis can't read failing the run
 * instead of passing silently.
 *
 * Not loaded by the application: Psalm loads it from psalm.xml.
 */
final class TwigTemplateAnalyzer extends FileAnalyzer
{
    #[\Override]
    public function analyze(?PsalmContext $file_context = null, ?PsalmContext $global_context = null): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $taint = $codebase->taint_flow_graph;
        if ($taint === null) {
            return;
        }

        TwigTemplatesPlugin::install();
        $twig = TemplateFileAnalyzer::getEnvironment($codebase);
        $name = TwigTemplatesPlugin::templateName($this->file_name);
        try {
            $source = $twig->getLoader()->getSourceContext($name);
            $tree = $twig->parse($twig->tokenize($source));
        } catch (Error $error) {
            throw new \RuntimeException(sprintf('The taints of the Twig template %s are not analyzed: %s', $name, $error->getMessage()), 0, $error);
        }

        $context = new Context($source, $taint, $twig, $codebase, $this, $file_context ?? new PsalmContext());
        (new NodeTraverser($twig, [new TaintAnalysisVisitor($context)]))->traverse($tree);
        $context->taintUnassignedVariables($name);
        $context->taintSinks($name);

        // What an HTML template outputs unescaped (a `raw` print, or an escaping strategy that leaves a taint) is HTML
        // sent to the visitor: report it at the template rather than wherever the rendered page goes next. A text
        // template (an email's plain text part) isn't HTML.
        if (!str_ends_with($name, '.html.twig')) {
            return;
        }
        $code = $source->getCode();
        $end = strpos($code, "\n");
        $sink = DataFlowNode::getForTaint(
            'twig output ' . $name,
            new CodeLocation\Raw($code, $source->getPath(), $source->getName(), 0, $end === false ? strlen($code) : $end),
            TaintKind::INPUT_HTML,
        );
        $taint->addSink($sink);
        $taint->addPath(Context::getForTemplate($name), $sink, 'arg');
    }
}
