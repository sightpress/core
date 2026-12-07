<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Fixtures\LargeSite;

/**
 * The words of the large site fixture: the same seed always gives the same pages, so two runs measure the same site.
 * British English and European Portuguese, so search has real words in both languages to stem and find.
 */
final class FixtureText
{
    private const array WORDS = [
        'en-GB' => [
            'library', 'river', 'garden', 'museum', 'concert', 'workshop', 'market', 'school', 'harbour', 'bridge',
            'reading', 'children', 'families', 'opening', 'hours', 'tickets', 'volunteers', 'history', 'walking', 'tour',
            'exhibition', 'collection', 'archive', 'paintings', 'letters', 'maps', 'photographs', 'recordings', 'talks', 'stories',
            'accessible', 'step-free', 'quiet', 'space', 'hearing', 'loop', 'large', 'print', 'guide', 'dogs',
            'winter', 'spring', 'summer', 'autumn', 'evening', 'morning', 'weekend', 'holiday', 'festival', 'season',
            'members', 'events', 'news', 'services', 'visits', 'learning', 'research', 'community', 'projects', 'support',
            'book', 'join', 'visit', 'explore', 'discover', 'share', 'listen', 'watch', 'read', 'write',
            'local', 'free', 'weekly', 'monthly', 'new', 'old', 'small', 'popular', 'friendly', 'open',
        ],
        'pt-PT' => [
            'biblioteca', 'rio', 'jardim', 'museu', 'concerto', 'oficina', 'mercado', 'escola', 'porto', 'ponte',
            'leitura', 'crianças', 'famílias', 'abertura', 'horário', 'bilhetes', 'voluntários', 'história', 'passeio', 'visita',
            'exposição', 'coleção', 'arquivo', 'pinturas', 'cartas', 'mapas', 'fotografias', 'gravações', 'palestras', 'histórias',
            'acessível', 'sem degraus', 'silêncio', 'espaço', 'audição', 'anel', 'letra', 'grande', 'guia', 'cães',
            'inverno', 'primavera', 'verão', 'outono', 'noite', 'manhã', 'fim de semana', 'feriado', 'festival', 'temporada',
            'sócios', 'eventos', 'notícias', 'serviços', 'visitas', 'aprendizagem', 'investigação', 'comunidade', 'projetos', 'apoio',
            'reservar', 'participar', 'conhecer', 'explorar', 'descobrir', 'partilhar', 'ouvir', 'ver', 'ler', 'escrever',
            'local', 'gratuito', 'semanal', 'mensal', 'novo', 'antigo', 'pequeno', 'popular', 'simpático', 'aberto',
        ],
    ];

    private int $state;

    public function __construct(int $seed = 20261206)
    {
        $this->state = $seed;
    }

    /**
     * A number from 0 to $below - 1 (a small linear congruential generator, the same on every PHP build).
     */
    public function number(int $below): int
    {
        $this->state = ($this->state * 1103515245 + 12345) & 0x7FFFFFFF;

        return $this->state % $below;
    }

    /**
     * @param 'en-GB'|'pt-PT' $locale
     */
    public function words(string $locale, int $count): string
    {
        $words = [];
        for ($i = 0; $i < $count; ++$i) {
            $words[] = self::WORDS[$locale][$this->number(count(self::WORDS[$locale]))];
        }

        return implode(' ', $words);
    }

    /**
     * @param 'en-GB'|'pt-PT' $locale
     */
    public function sentence(string $locale, int $count = 12): string
    {
        return ucfirst($this->words($locale, $count)) . '.';
    }

    /**
     * @param 'en-GB'|'pt-PT' $locale
     */
    public function title(string $locale): string
    {
        return ucfirst($this->words($locale, 3 + $this->number(3)));
    }

    /**
     * Paragraphs as rich text, with a link and strong words now and then.
     *
     * @param 'en-GB'|'pt-PT' $locale
     */
    public function paragraphs(string $locale, int $count): string
    {
        $html = '';
        for ($i = 0; $i < $count; ++$i) {
            $html .= sprintf('<p>%s <strong>%s</strong> %s <a href="/">%s</a>.</p>', $this->sentence($locale, 14), $this->words($locale, 2), $this->words($locale, 10), $this->words($locale, 2));
        }

        return $html;
    }
}
