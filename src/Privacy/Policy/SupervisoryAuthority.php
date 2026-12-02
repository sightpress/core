<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Policy;

use DateTimeZone;
use SightPress\Core\Tenant\LocaleFallback;

/**
 * The data protection authority people can complain to, by the country the owner is in: the UK's, Switzerland's and
 * those of the EEA as the European Data Protection Board lists them (checked 2026-11-30).
 */
final class SupervisoryAuthority
{
    public const array ALL = [
        'GB' => ['ICO', 'https://ico.org.uk/make-a-complaint/'],
        'CH' => ['Federal Data Protection and Information Commissioner (FDPIC)', 'https://www.edoeb.admin.ch/en'],
        'AT' => ['Österreichische Datenschutzbehörde', 'https://www.dsb.gv.at/'],
        'BE' => ['Autorité de protection des données – Gegevensbeschermingsautoriteit (APD-GBA)', 'https://www.autoriteprotectiondonnees.be/'],
        'BG' => ['Commission for Personal Data Protection', 'https://www.cpdp.bg/'],
        'HR' => ['Agencija za zaštitu osobnih podataka (AZOP)', 'https://www.azop.hr/'],
        'CY' => ['Γραφείο Επιτρόπου Προστασίας Δεδομένων Προσωπικού Χαρακτήρα', 'https://www.dataprotection.gov.cy/'],
        'CZ' => ['Office for Personal Data Protection', 'https://uoou.gov.cz/'],
        'DK' => ['Datatilsynet', 'https://www.datatilsynet.dk/'],
        'EE' => ['Andmekaitse Inspektsioon', 'https://www.aki.ee/'],
        'FI' => ['Office of the Data Protection Ombudsman', 'https://www.tietosuoja.fi/en/'],
        'FR' => ['Commission Nationale de l’Informatique et des Libertés (CNIL)', 'https://www.cnil.fr/'],
        'DE' => ['Die Bundesbeauftragte für den Datenschutz und die Informationsfreiheit (BfDI)', 'https://www.bfdi.bund.de/'],
        'GR' => ['Αρχή Προστασίας Δεδομένων Προσωπικού Χαρακτήρα', 'https://www.dpa.gr/'],
        'HU' => ['Hungarian National Authority for Data Protection and Freedom of Information', 'https://www.naih.hu/'],
        'IE' => ['Data Protection Commission', 'https://www.dataprotection.ie/'],
        'IT' => ['Garante per la protezione dei dati personali', 'https://www.garanteprivacy.it/'],
        'LV' => ['Data State Inspectorate', 'https://www.dvi.gov.lv/'],
        'LT' => ['State Data Protection Inspectorate', 'https://vdai.lrv.lt/'],
        'LU' => ['Commission Nationale pour la Protection des Données', 'https://www.cnpd.lu/'],
        'MT' => ['Office of the Information and Data Protection Commissioner', 'https://www.idpc.org.mt/'],
        'NL' => ['Autoriteit Persoonsgegevens', 'https://autoriteitpersoonsgegevens.nl/'],
        'PL' => ['Urząd Ochrony Danych Osobowych', 'https://uodo.gov.pl/'],
        'PT' => ['Comissão Nacional de Proteção de Dados (CNPD)', 'https://www.cnpd.pt/'],
        'RO' => ['The National Supervisory Authority for Personal Data Processing', 'https://www.dataprotection.ro/'],
        'SK' => ['Úrad na ochranu osobných údajov Slovenskej republiky', 'https://www.dataprotection.gov.sk/'],
        'SI' => ['Information Commissioner of the Republic of Slovenia', 'https://www.ip-rs.si/'],
        'ES' => ['Agencia Española de Protección de Datos (AEPD)', 'https://www.aepd.es/'],
        'SE' => ['Integritetsskyddsmyndigheten', 'https://www.imy.se/'],
        'IS' => ['Persónuvernd', 'https://www.personuvernd.is/'],
        'LI' => ['Data Protection Authority, Principality of Liechtenstein', 'https://www.datenschutzstelle.li/'],
        'NO' => ['Datatilsynet', 'https://www.datatilsynet.no/'],
    ];

    /** The names of the ones that have an official name in more than one language: country => language => name. */
    private const array NAMES = [
        'CH' => [
            'de' => 'Eidgenössischer Datenschutz- und Öffentlichkeitsbeauftragter (EDÖB)',
            'fr' => 'Préposé fédéral à la protection des données et à la transparence (PFPDT)',
            'it' => 'Incaricato federale della protezione dei dati e della trasparenza (IFPDT)',
        ],
        'BE' => ['fr' => 'Autorité de protection des données (APD)', 'de' => 'Datenschutzbehörde (DSB)'],
        'LI' => ['de' => 'Datenschutzstelle Fürstentum Liechtenstein'],
    ];

    /**
     * @param string $locale the language of the text it is named in
     *
     * @return array{string, string}|null its name and address
     */
    public static function of(?string $country, string $locale = 'en-GB'): ?array
    {
        $authority = self::ALL[$country ?? ''] ?? null;

        return $authority === null ? null : [self::NAMES[$country ?? ''][LocaleFallback::language($locale)] ?? $authority[0], $authority[1]];
    }

    /**
     * Whether data that goes there leaves the United Kingdom, the European Economic Area and Switzerland.
     */
    public static function isTransfer(string $country): bool
    {
        return !isset(self::ALL[$country]);
    }

    /**
     * The country of a time zone, as a first guess of where the owner is; null when it isn't one of the list.
     */
    public static function guess(string $timezone): ?string
    {
        $location = in_array($timezone, DateTimeZone::listIdentifiers(), true) ? new DateTimeZone($timezone)->getLocation() : false;
        $country = $location === false ? null : $location['country_code'];

        return isset(self::ALL[$country ?? '']) ? $country : null;
    }
}
