<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Http\Form\Field;
use SightPress\Core\Http\Form\FieldType;
use SightPress\Core\Http\Form\Form;
use SightPress\Core\Http\Form\FormValidator;
use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Core\Privacy\Policy\LawfulBases;
use SightPress\Core\Privacy\Policy\PolicyFacts;
use SightPress\Core\Privacy\Policy\ProcessingRecord;
use SightPress\Core\Privacy\PrivacyModule;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Template\Message;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Privacy\LawfulBasis;
use Slim\Exception\HttpForbiddenException;

/**
 * *Settings → Privacy → Record of processing* (`/admin/settings/privacy/record`, GD-5): who is responsible, what the site
 * keeps and who else gets it, as tables and as a CSV file (`…/record.csv`), and the lawful basis of each data set, which
 * is only suggested until the owner decides. Needs `privacy.manage`.
 */
final readonly class ProcessingRecordHandler implements RequestHandlerInterface
{
    public const string PATH = '/admin/settings/privacy/record';

    public const string CSV_PATH = '/admin/settings/privacy/record.csv';

    /** The choice that leaves a lawful basis as suggested. */
    private const string SUGGESTED = 'suggested';

    public function __construct(
        private AdminScreens $screens,
        private FormValidator $validator,
        private ResponseFactoryInterface $responses,
        private ProcessingRecord $record,
        private PolicyFacts $facts,
        private LawfulBases $bases,
        private PrivacyText $text,
        private Site $site,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = Actor::fromRequest($request);
        if (!$actor->has(PrivacyModule::MANAGE)) {
            throw new HttpForbiddenException($request);
        }
        $locale = $this->text->locale($request);
        if ($request->getUri()->getPath() === self::CSV_PATH) {
            return $this->csv($locale);
        }
        $form = $this->form($locale);
        if ($request->getMethod() === 'POST') {
            $body = $request->getParsedBody();
            $form = $this->validator->submit($form, is_array($body) ? $body : []);
            if ($form->isValid()) {
                $bases = [];
                foreach (array_keys($this->facts->dataSets()) as $key) {
                    $chosen = $form->text(self::field($key));
                    $bases[$key] = $chosen === self::SUGGESTED ? '' : $chosen;
                }
                $changed = $this->bases->change($bases, $actor->userId);

                return $this->screens->redirect($request, self::PATH, $changed === [] ? new Message('Nothing was changed.') : new Message('The lawful bases have been saved.'));
            }
        }

        return $this->screens->render($request, '@privacy/record.html.twig', [
            'controller' => $this->record->controller($locale),
            'set_headings' => $this->record->dataSetHeadings($locale),
            'sets' => $this->record->dataSets($locale),
            'processor_headings' => $this->record->processorHeadings($locale),
            'processors' => $this->record->processors($locale),
            'form' => $form,
            'action' => self::PATH,
            'csv_path' => self::CSV_PATH,
            'settings_path' => PrivacySettingsHandler::PATH,
        ], $form->submitted && !$form->isValid() ? 422 : 200);
    }

    private function form(string $locale): Form
    {
        $fields = [];
        $values = [];
        foreach ($this->facts->dataSets() as $key => $set) {
            $choices = [self::SUGGESTED => new Message('As suggested: {basis}', ['basis' => LawfulBases::label($set->lawfulBasis)])];
            foreach (LawfulBasis::cases() as $basis) {
                $choices[$basis->value] = LawfulBases::label($basis);
            }
            $fields[] = new Field(self::field($key), new Message('{what}', ['what' => $this->text->translate($set->label, $locale)]), FieldType::Select, choices: $choices);
            $values[self::field($key)] = $this->bases->chosen($set)->value ?? self::SUGGESTED;
        }

        return Form::create('bases', ...$fields)->withValues($values);
    }

    private static function field(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    private function csv(string $locale): ResponseInterface
    {
        $response = $this->responses->createResponse()
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', sprintf('attachment; filename="record-of-processing-%s.csv"', $this->site->slug))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        $response->getBody()->write($this->record->csv($locale));

        return $response;
    }
}
