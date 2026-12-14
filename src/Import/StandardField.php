<?php

declare(strict_types=1);

namespace SchoolAdministration\Import;

/**
 * Standard fields that columns of a data source can be mapped to.
 * Columns without a standard field stay available as free fields.
 */
enum StandardField: string
{
    case TRAINEE_LAST_NAME = 'trainee_last_name';
    case TRAINEE_FIRST_NAME = 'trainee_first_name';
    case TRAINEE_CLASS = 'trainee_class';
    case TRAINEE_LOGIN = 'trainee_login';
    case COMPANY = 'company';
    case TRAINER_SALUTATION = 'trainer_salutation';
    case TRAINER_TITLE = 'trainer_title';
    case TRAINER_LAST_NAME = 'trainer_last_name';
    case TRAINER_FIRST_NAME = 'trainer_first_name';
    case TRAINER_EMAIL = 'trainer_email';
    case TRAINER_PHONE = 'trainer_phone';
    case STREET = 'street';
    case POSTAL_CODE = 'postal_code';
    case CITY = 'city';
    case CLASS_TEACHER = 'class_teacher';

    /**
     * Known column names (German and English), already normalized
     * with ColumnMatcher::normalize().
     *
     * @return list<string>
     */
    public function synonyms(): array
    {
        return match ($this) {
            self::TRAINEE_LAST_NAME => ['nachname', 'name', 'schuelernachname', 'schuelername', 'azubinachname', 'lastname', 'surname', 'traineelastname', 'studentlastname', 'familienname'],
            self::TRAINEE_FIRST_NAME => ['vorname', 'schuelervorname', 'azubivorname', 'firstname', 'givenname', 'traineefirstname', 'studentfirstname', 'rufname'],
            self::TRAINEE_CLASS => ['klasse', 'klassenbezeichnung', 'class', 'classname', 'form', 'lerngruppe'],
            self::TRAINEE_LOGIN => ['login', 'benutzername', 'username', 'iliaslogin', 'iservlogin', 'account'],
            self::COMPANY => ['betrieb', 'ausbildungsbetrieb', 'firma', 'unternehmen', 'company', 'employer', 'betriebsname', 'firmenname'],
            // a column only called "Anrede" is often the one of the trainee: never the trainer's
            self::TRAINER_SALUTATION => ['ausbilderanrede', 'ausbildendeanrede', 'ansprechpartneranrede', 'trainersalutation'],
            self::TRAINER_TITLE => ['titel', 'ausbildertitel', 'title', 'trainertitle'],
            self::TRAINER_LAST_NAME => ['ausbilder', 'ausbildernachname', 'ausbildername', 'ausbildende', 'ausbildendenachname', 'ansprechpartner', 'ansprechpartnernachname', 'betreuer', 'betreuernachname', 'trainer', 'trainerlastname', 'trainername', 'contactperson', 'contactlastname'],
            self::TRAINER_FIRST_NAME => ['ausbildervorname', 'ausbildendevorname', 'ansprechpartnervorname', 'betreuervorname', 'trainerfirstname', 'contactfirstname'],
            self::TRAINER_EMAIL => ['email', 'mail', 'emailadresse', 'ausbilderemail', 'ausbildendeemail', 'betriebemail', 'traineremail', 'contactemail', 'emailaddress'],
            self::TRAINER_PHONE => ['telefon', 'tel', 'telefonnummer', 'ausbildertelefon', 'phone', 'trainerphone', 'phonenumber'],
            self::STREET => ['strasse', 'str', 'strassehausnummer', 'anschrift', 'adresse', 'betriebstrasse', 'street', 'address', 'streetaddress'],
            self::POSTAL_CODE => ['plz', 'postleitzahl', 'betriebplz', 'postalcode', 'zip', 'zipcode', 'postcode'],
            self::CITY => ['ort', 'stadt', 'wohnort', 'betriebort', 'city', 'town'],
            self::CLASS_TEACHER => ['klassenlehrer', 'klassenlehrerin', 'klassenlehrkraft', 'lehrer', 'lehrkraft', 'classteacher', 'teacher'],
        };
    }
}
