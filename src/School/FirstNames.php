<?php

declare(strict_types=1);

namespace SchoolAdministration\School;

use SchoolAdministration\Modules\Absent\Data\Student;

/**
 * A PROPOSAL of the salutation of a trainer from the first name (user
 * decision 2026-12-27, "ja" to "das Plugin schlägt die Anrede nach dem
 * Vornamen vor … ohne deinen Klick kommt kein Vorschlag in einen Brief").
 * Only common first names that are clearly male or female in Germany are
 * listed (written by hand for the plugin, no external list, no name leaves
 * the server); names used for both (Kim, Andrea, Kai, Deniz …) are left out
 * on purpose and get no proposal. A proposal is only preselected in the list
 * "Ausbilder*innen ohne Anrede"; it counts only once somebody saves it.
 */
final class FirstNames
{
    private const MALE = [
        // German
        'achim', 'adam', 'adrian', 'albert', 'alexander', 'alfred', 'alois', 'andreas', 'anton', 'armin', 'arne', 'arnd', 'arnold', 'artur', 'arthur', 'axel',
        'benedikt', 'benjamin', 'benno', 'bernd', 'bernhard', 'bert', 'bertram', 'björn', 'bodo', 'boris', 'bruno', 'burkhard',
        'carl', 'carsten', 'christian', 'christoph', 'christopher', 'claus', 'clemens', 'constantin', 'cornelius',
        'daniel', 'david', 'dennis', 'detlef', 'detlev', 'dieter', 'dietmar', 'dietrich', 'dirk', 'dominik', 'eberhard', 'eckhard', 'edgar', 'eduard', 'egon', 'elias', 'emil', 'erich', 'erik', 'eric', 'ernst', 'erwin', 'eugen',
        'fabian', 'felix', 'ferdinand', 'finn', 'florian', 'frank', 'franz', 'fred', 'frederik', 'friedrich', 'fritz',
        'georg', 'gerald', 'gerd', 'gerhard', 'gernot', 'gert', 'gregor', 'guido', 'günter', 'günther', 'gunnar', 'gustav',
        'hagen', 'hannes', 'hans', 'harald', 'hartmut', 'heiko', 'heinrich', 'heinz', 'helmut', 'hendrik', 'henning', 'henrik', 'herbert', 'hermann', 'holger', 'horst', 'hubert', 'hugo',
        'ingo', 'jakob', 'jan', 'janik', 'jannik', 'jens', 'jochen', 'joachim', 'johann', 'johannes', 'jonas', 'jonathan', 'jörg', 'jürgen', 'josef', 'joseph', 'julian', 'julius', 'justus',
        'karl', 'karsten', 'kevin', 'klaus', 'knut', 'konrad', 'konstantin', 'kurt', 'lars', 'lennart', 'leon', 'leonard', 'lothar', 'lukas', 'lucas', 'ludwig', 'lutz',
        'malte', 'manfred', 'manuel', 'marc', 'marcel', 'marco', 'marcus', 'mario', 'marius', 'mark', 'markus', 'martin', 'mathias', 'matthias', 'max', 'maximilian', 'michael', 'mike', 'moritz',
        'niklas', 'nils', 'nico', 'nikolaus', 'norbert', 'olaf', 'oliver', 'oskar', 'oscar', 'otto',
        'pascal', 'patrick', 'paul', 'peter', 'philipp', 'phillip', 'rainer', 'ralf', 'ralph', 'reiner', 'reinhard', 'reinhold', 'rené', 'rene', 'richard', 'robert', 'roland', 'rolf', 'roman', 'rudolf', 'rüdiger', 'rudi',
        'sebastian', 'siegfried', 'simon', 'stefan', 'steffen', 'stephan', 'sven', 'thilo', 'tilo', 'thomas', 'thorsten', 'torsten', 'till', 'tim', 'timo', 'tobias', 'tom', 'udo', 'ulf', 'ulrich', 'uwe',
        'valentin', 'viktor', 'volker', 'walter', 'werner', 'wilfried', 'wilhelm', 'willi', 'winfried', 'wolf', 'wolfgang',
        // Turkish, Arabic, Eastern European, Southern European
        'ahmet', 'ahmed', 'ali', 'murat', 'mehmet', 'mustafa', 'hasan', 'hassan', 'hüseyin', 'ibrahim', 'ismail', 'emre', 'burak', 'serkan', 'kemal', 'osman', 'ömer', 'yusuf', 'mohammed', 'mohamed', 'muhammed', 'mahmoud', 'omar', 'karim', 'tarik',
        'andrzej', 'piotr', 'krzysztof', 'tomasz', 'pawel', 'paweł', 'marek', 'dmitri', 'sergej', 'sergei', 'igor', 'wladimir', 'vladimir', 'oleg', 'jurij', 'waldemar', 'eduardo',
        'giuseppe', 'giovanni', 'antonio', 'francesco', 'luigi', 'pedro', 'josé', 'jose', 'juan', 'carlos', 'miguel', 'dimitrios', 'georgios', 'nikolaos',
    ];

    private const FEMALE = [
        // German
        'agnes', 'alexandra', 'alina', 'amelie', 'angela', 'angelika', 'anja', 'anke', 'anna', 'anne', 'annette', 'annika', 'antje', 'astrid',
        'barbara', 'beate', 'bettina', 'bianca', 'birgit', 'brigitte', 'britta', 'carina', 'carla', 'carmen', 'carolin', 'caroline', 'charlotte', 'christa', 'christiane', 'christina', 'christine', 'claudia', 'cornelia',
        'dagmar', 'daniela', 'denise', 'diana', 'doris', 'dorothea', 'edith', 'elena', 'elisabeth', 'elke', 'ellen', 'emily', 'emma', 'erika', 'eva', 'franziska', 'frauke', 'friederike',
        'gabi', 'gaby', 'gerda', 'gisela', 'gudrun', 'hanna', 'hannah', 'heide', 'heike', 'helga', 'helene', 'hildegard', 'ilona', 'ina', 'ines', 'inga', 'inge', 'ingrid', 'iris', 'irene', 'isabel', 'isabell',
        'jana', 'janina', 'jasmin', 'jennifer', 'jessica', 'johanna', 'julia', 'juliane', 'jutta', 'karin', 'katharina', 'kathrin', 'katrin', 'katja', 'kerstin', 'kirsten', 'klara', 'clara', 'kristina',
        'laura', 'lea', 'lena', 'lina', 'linda', 'lisa', 'luisa', 'louisa', 'mareike', 'maren', 'margarete', 'margit', 'maria', 'marie', 'marina', 'marion', 'marlene', 'martina', 'melanie', 'meike', 'mia', 'michaela', 'miriam', 'monika', 'nadine', 'nadja', 'natalie', 'nicole', 'nina', 'nora',
        'olga', 'patricia', 'paula', 'petra', 'pia', 'ramona', 'rebecca', 'regina', 'renate', 'rita', 'rosemarie', 'ruth', 'sabine', 'sabrina', 'sandra', 'sara', 'sarah', 'silke', 'silvia', 'sylvia', 'sina', 'sofia', 'sophia', 'sophie', 'stefanie', 'stephanie', 'susanne', 'svenja',
        'tamara', 'tanja', 'theresa', 'tina', 'ulrike', 'ursula', 'ute', 'vanessa', 'vera', 'verena', 'veronika', 'viktoria', 'waltraud', 'yvonne',
        // Turkish, Arabic, Eastern European, Southern European
        'ayşe', 'ayse', 'fatma', 'fatima', 'emine', 'zeynep', 'elif', 'merve', 'esra', 'büşra', 'busra', 'hatice', 'leyla', 'aylin', 'yasemin', 'meryem', 'amira', 'aisha', 'yasmin',
        'agnieszka', 'katarzyna', 'małgorzata', 'malgorzata', 'joanna', 'magdalena', 'ewa', 'irina', 'natalia', 'tatjana', 'swetlana', 'svetlana', 'ludmila', 'galina', 'jelena', 'oksana',
        'giulia', 'francesca', 'chiara', 'rosa', 'ana', 'lucia', 'isabella', 'eleni',
    ];

    /** Student::MALE, Student::FEMALE or '' (no proposal) for the first given name ("Jan-Hendrik": Jan). */
    public static function genderOf(string $first): string
    {
        $word = preg_split('/[\s\-]+/u', trim($first))[0] ?? '';
        $word = mb_strtolower(trim($word, '.'));
        if ($word === '' || mb_strlen($word) < 2) {
            return '';
        }
        $male = in_array($word, self::MALE, true);
        $female = in_array($word, self::FEMALE, true);
        if ($male === $female) {
            return '';
        }
        return $male ? Student::MALE : Student::FEMALE;
    }
}
