<?php
/** Données fictives de la recette. Refuse toute base dont le nom ne finit pas par « _e2e ». */
use App\Entity\{Firm,FirmServiceOffering,Hospital,InterventionType,MaterialItem,RecurrenceRule,ShiftPeriodConfig,SiteGroup,SiteGroupMembership,SiteMembership,SurgeonSchedulePost,User};
use App\Enum\{EmploymentType,MissionType,RecurrenceFrequency,ShiftPeriod};
$root = getcwd(); require $root.'/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv($root.'/.env');
$k = new App\Kernel('prod', false); $k->boot(); $em = $k->getContainer()->get('doctrine')->getManager();
if (!str_ends_with($em->getConnection()->getDatabase(), '_e2e')) { fwrite(STDERR, "base refusée\n"); exit(1); }
$pw = password_hash('Recette123!', PASSWORD_BCRYPT, ['cost' => 4]);
$ids = ['users' => [], 'sites' => [], 'posts' => []]; $all = [];
$user = function (string $role, string $first) use ($em, $pw, &$all) {
    $u = (new User())->setEmail(strtolower($first).'@surgicalhub.test');
    $u->setRoles([$role]); $u->setActive(true); $u->setFirstname($first); $u->setLastname('Recette'); $u->setPassword($pw); $u->setPhone('+32470000000');
    if ($role === 'ROLE_INSTRUMENTIST') { $u->setEmploymentType(EmploymentType::FREELANCER); $u->setHourlyRate('50.00'); $u->setConsultationFee('40.00'); $u->setInstrumentistOnboardingCompletedAt(new DateTimeImmutable()); }
    $u->setProfilePicturePath('/uploads/recette.png');   // évite l'invite « Ajoutez votre photo de profil »
    $em->persist($u); return $all[$first] = $u;
};
$user('ROLE_ADMIN', 'Ada'); $manon = $user('ROLE_MANAGER', 'Manon'); $user('ROLE_MANAGER', 'Marc');
foreach (['Anne', 'Bruno', 'Carla', 'Denis'] as $n) $user('ROLE_SURGEON', $n);
foreach (['Ines', 'Iris', 'Ilan', 'Ivan'] as $n) $user('ROLE_INSTRUMENTIST', $n);
$sites = [];
foreach (['Alpha', 'Beta', 'Gamma'] as $n) {
    $h = (new Hospital())->setName($n); $h->setAddress("Rue de la Recette 1, $n"); $em->persist($h); $sites[$n] = $h;
    foreach ([[ShiftPeriod::MATIN, '08:00', '13:00'], [ShiftPeriod::APRES_MIDI, '13:00', '18:00'], [ShiftPeriod::JOURNEE, '08:00', '18:00']] as [$p, $s, $e]) {
        $c = new ShiftPeriodConfig(); $c->setSite($h)->setPeriod($p)->setStartTime(new DateTimeImmutable($s))->setEndTime(new DateTimeImmutable($e)); $em->persist($c);
    }
}
$g = (new SiteGroup())->setName('Groupe Recette')->setCreatedBy($manon); $em->persist($g);
foreach (['Alpha', 'Beta'] as $n) { $m = new SiteGroupMembership(); $m->setGroup($g); $m->setSite($sites[$n]); $em->persist($m); }
$aff = ['Ada' => ['Alpha', 'Beta', 'Gamma'], 'Manon' => ['Alpha', 'Beta', 'Gamma'], 'Marc' => ['Alpha', 'Beta', 'Gamma'],
    'Anne' => ['Alpha'], 'Bruno' => ['Alpha', 'Beta'], 'Carla' => ['Beta'], 'Denis' => ['Gamma'],
    'Ines' => ['Alpha'], 'Iris' => ['Alpha', 'Beta'], 'Ilan' => ['Beta']];   // Ivan : aucune affiliation
foreach ($aff as $u => $ss) foreach ($ss as $s) { $m = new SiteMembership(); $m->setUser($all[$u])->setSite($sites[$s])->setSiteRole(str_replace('ROLE_', '', $all[$u]->getRoles()[0])); $em->persist($m); }
$posts = [];
// Anne lundi matin Alpha avec Ines ; Bruno mardi matin Beta avec Iris ; Bruno jeudi après-midi Alpha, une semaine sur deux, à pourvoir.
foreach (['anne' => ['Anne', 'Alpha', 'Ines', 1, '2027-01-04', 1, ShiftPeriod::MATIN], 'bruno' => ['Bruno', 'Beta', 'Iris', 2, '2027-01-05', 1, ShiftPeriod::MATIN], 'libre' => ['Bruno', 'Alpha', null, 4, '2027-01-07', 2, ShiftPeriod::APRES_MIDI]] as $key => [$su, $s, $i, $wd, $d, $int, $per]) {
    $r = new RecurrenceRule(); $r->setFrequency(RecurrenceFrequency::WEEKLY); $r->setInterval($int); $r->setWeekdays([$wd]); $r->setAnchorDate(new DateTimeImmutable($d));
    $p = new SurgeonSchedulePost(); $p->setSurgeon($all[$su]); $p->setSite($sites[$s]); $p->setType(MissionType::BLOCK); $p->setPeriod($per); $p->setRecurrence($r);
    if ($i) $p->setInstrumentist($all[$i]); $p->setStartDate(new DateTimeImmutable($d)); $p->setCreatedBy($manon); $em->persist($p); $posts[$key] = $p;
}
$firm = new Firm(); $firm->setName('Firme Recette'); $firm->setActive(true); $firm->setBillingEmail('firme@surgicalhub.test'); $em->persist($firm);
foreach ([['PTG', 'Prothèse totale de genou'], ['PTH', 'Prothèse totale de hanche']] as [$c, $l]) {
    $t = new InterventionType(); $t->setCode($c); $t->setLabel($l); $t->setActive(true); $em->persist($t);
    $o = new FirmServiceOffering(); $o->setFirm($firm)->setInterventionType($t); $o->setActive(true); $em->persist($o);
}
$mi = new MaterialItem(); $mi->setFirm($firm); $mi->setReferenceCode('REC-001'); $mi->setLabel('Vis de recette'); $mi->setUnit('pièce'); $mi->setIsImplant(false); $mi->setActive(true); $em->persist($mi);
$em->flush();
foreach ($all as $n => $u) $ids['users'][$n] = $u->getId();
foreach ($sites as $n => $h) $ids['sites'][$n] = $h->getId();
foreach ($posts as $n => $p) $ids['posts'][$n] = $p->getId();
$ids['group'] = $g->getId(); $ids['firm'] = $firm->getId();
file_put_contents($root.'/../e2e/.run/seed.json', json_encode($ids, JSON_PRETTY_PRINT));
echo 'seed : '.count($all)." comptes, ".count($sites)." sites, ".count($posts)." postes\n";
