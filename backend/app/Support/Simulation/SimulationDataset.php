<?php

namespace App\Support\Simulation;

use App\Enums\LinkageRequestStatus;
use App\Enums\MexicanState;
use App\Enums\SetupDeliveryMethod;
use App\Models\AccountAuditEvent;
use App\Models\StudentDisclosure;
use App\Support\CatalogSlug;
use App\Support\SkillSeedCatalog;
use App\Support\SocialSecurityNumber;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Genera un volumen realista de datos aleatorios para la simulación de carga (tarea transversal). Inserta por lotes
 * directamente en PostgreSQL respetando todas las restricciones del esquema, y calcula las ubicaciones con el
 * catálogo INEGI igual que la aplicación. Con la misma semilla produce los mismos datos.
 */
final class SimulationDataset
{
    public const DOMAIN = 'sim.test';

    private const MAX_PARAMETERS = 60000;

    private Randomizer $random;

    private CarbonImmutable $now;

    private CarbonImmutable $start;

    private string $passwordHash;

    /** @var array<string, list<array{code: string, name: string}>> municipios por estado */
    private array $municipalities = [];

    /** @var array<string, int> slug → id */
    private array $skills = [];

    /** @var array<string, list<string>> área → slugs técnicos */
    private array $areaSkills = [];

    /** @var list<string> */
    private array $softSkills = [];

    /** @var list<array<string, mixed>> eventos de account_audit_events, que se insertan al final */
    private array $auditEvents = [];

    /**
     * @param  array{institutions: int, students: int, companies: int, opportunities: int, linkages: int, state: string, seed: int}  $options
     */
    public function __construct(private readonly array $options, private readonly ?Closure $progress = null)
    {
        $this->random = new Randomizer(new Mt19937($options['seed']));
        $this->now = CarbonImmutable::now()->startOfMinute();
        $this->start = $this->now->subMonths(6);
    }

    /** @return array{admin: string, secretary: string, institution: string, company: string} correos de demostración */
    public function run(string $password): array
    {
        $this->passwordHash = Hash::make($password);
        $this->loadMunicipalities();

        return DB::transaction(function (): array {
            $admin = $this->createAdmin();
            $secretaries = $this->createSecretaries($admin);
            $institutions = $this->createInstitutions($admin);
            $this->createSkills();
            $students = $this->createStudents($institutions);
            $companies = $this->createCompanies($secretaries);
            $opportunities = $this->createOpportunities($companies);
            $this->createLinkages($students, $institutions, $companies, $opportunities);
            $this->createAuditEvents($admin, $institutions, $companies);

            return [
                'admin' => 'admin@'.self::DOMAIN,
                'secretary' => 'secretaria01@'.self::DOMAIN,
                'institution' => 'institucion01-1@'.self::DOMAIN,
                'company' => 'empresa001-1@'.self::DOMAIN,
            ];
        });
    }

    private function loadMunicipalities(): void
    {
        foreach (DB::table('municipalities')->orderBy('code')->get(['code', 'state_code', 'name']) as $row) {
            $this->municipalities[$row->state_code][] = ['code' => $row->code, 'name' => $row->name];
        }
        if (! isset($this->municipalities[$this->options['state']])) {
            throw new \RuntimeException("El estado {$this->options['state']} no tiene municipios en el catálogo.");
        }
    }

    private function createAdmin(): int
    {
        return $this->insertUsers([$this->user('Administración del Banco de Talentos', 'admin', 'ADMIN', $this->start->subMonth())])[0];
    }

    /** @return list<int> */
    private function createSecretaries(int $admin): array
    {
        $rows = [];
        for ($i = 1; $i <= 8; $i++) {
            $rows[] = $this->user($this->personName(), sprintf('secretaria%02d', $i), 'SECRETARY',
                $this->start->subDays(25 - $i), ['created_by' => $admin]);
        }
        $this->report('Cuentas de la Secretaría', count($rows));

        return $this->insertUsers($rows);
    }

    /** @return array<int, array{active: bool, created: CarbonImmutable, users: list<int>, prefix: string}> */
    private function createInstitutions(int $admin): array
    {
        $state = $this->options['state'];
        $towns = $this->random->shuffleArray($this->municipalities[$state]);
        $institutions = [];

        for ($i = 1; $i <= $this->options['institutions']; $i++) {
            [$label, $prefix, $cctType] = SimulationCatalog::INSTITUTION_TYPES[($i - 1) % count(SimulationCatalog::INSTITUTION_TYPES)];
            // Las primeras llevan un nombre ficticio, para que una demostración no use el de un plantel real.
            $names = SimulationCatalog::INSTITUTION_NAMES[$state] ?? SimulationCatalog::INSTITUTION_NAMES['*'];
            $name = $names[$i - 1] ?? $label.' '.$towns[($i - 1) % count($towns)]['name'];
            $created = $this->start->addDays($i);
            $active = $i < $this->options['institutions'] || $this->options['institutions'] === 1;
            $id = $this->insertReturning('institutions', [[
                'name' => $name,
                'cct' => sprintf('%s%s%04d%s', $state, $cctType, $i, chr(65 + $i % 26)),
                'contact_name' => $this->personName(),
                'contact_position' => $this->chance(0.7) ? $this->pick(['Jefatura de Vinculación', 'Coordinación del Modelo Dual', 'Dirección Académica']) : null,
                'contact_email' => sprintf('vinculacion@inst%02d.%s', $i, self::DOMAIN),
                'contact_phone' => $this->chance(0.7) ? sprintf('+52 %s %03d %04d', SimulationCatalog::PHONE_AREA_CODES[$state] ?? SimulationCatalog::PHONE_AREA_CODES['*'], $this->random->getInt(100, 999), $this->random->getInt(0, 9999)) : null,
                'is_active' => $active,
                // Con su perfil capturado, la bienvenida ya terminó (HU-S16-06).
                'onboarding_dismissed_at' => $created,
                'created_at' => $created,
                'updated_at' => $created,
            ]])[0];

            $users = [];
            $accounts = $this->random->getInt(2, 4);
            for ($k = 1; $k <= $accounts; $k++) {
                // La primera cuenta de cada institución siempre está configurada: es la de demostración.
                $pending = $k > 1 && $this->chance(0.1);
                $users[] = $this->user($this->personName(), sprintf('institucion%02d-%d', $i, $k), 'INSTITUTION',
                    $created->addHours($k), ['institution_id' => $id, 'created_by' => $admin, 'password_setup_required' => $pending]);
            }
            $ids = $this->insertUsers($users);
            $configured = array_values(array_filter($ids, fn (int $user, int $index) => ! $users[$index]['password_setup_required'], ARRAY_FILTER_USE_BOTH));
            $institutions[$id] = ['active' => $active, 'created' => $created, 'users' => $configured, 'prefix' => $prefix.str_pad((string) $i, 2, '0', STR_PAD_LEFT)];
        }
        $this->report('Instituciones', count($institutions));
        $this->createInvitedInstitutions($admin);

        return $institutions;
    }

    /** HU-S16-06: dos instituciones recién invitadas, sin alumnos: una con el acceso pendiente y otra con el perfil incompleto. */
    private function createInvitedInstitutions(int $admin): void
    {
        $invitations = [['invitada-inst1', true], ['invitada-inst2', false]];
        foreach ($invitations as $index => [$local, $pending]) {
            $created = $this->now->subDays(6 - 2 * $index);
            $id = $this->insertReturning('institutions', [[
                'name' => null, 'is_active' => true, 'onboarding_dismissed_at' => null, 'created_at' => $created, 'updated_at' => $created,
            ]])[0];
            $this->insertUsers([$this->user($local.'@'.self::DOMAIN, $local, 'INSTITUTION', $created,
                ['institution_id' => $id, 'created_by' => $admin, 'password_setup_required' => $pending])]);
            $this->audit($admin, AccountAuditEvent::INSTITUTION_INVITED, 'institution', $id, $created);
        }
        $this->report('Instituciones invitadas', count($invitations));
    }

    private function createSkills(): void
    {
        // El catálogo semilla real (HU-S10-01), con sus alias; las de la simulación que falten se agregan.
        $rows = [];
        foreach (SkillSeedCatalog::rows() as $skill) {
            $rows[$skill['slug']] = ['name' => $skill['name'], 'slug' => $skill['slug'], 'kind' => $skill['kind'],
                'aliases' => json_encode($skill['aliases']), 'created_at' => $this->start, 'updated_at' => $this->start];
        }
        foreach (SimulationCatalog::TECHNICAL_SKILLS as $area => $names) {
            foreach ($names as $name) {
                $slug = CatalogSlug::from($name);
                $this->areaSkills[$area][] = $slug;
                $rows[$slug] ??= ['name' => $name, 'slug' => $slug, 'kind' => 'technical', 'aliases' => '[]', 'created_at' => $this->start, 'updated_at' => $this->start];
            }
        }
        foreach (SimulationCatalog::SOFT_SKILLS as $name) {
            $slug = CatalogSlug::from($name);
            $this->softSkills[] = $slug;
            $rows[$slug] ??= ['name' => $name, 'slug' => $slug, 'kind' => 'soft', 'aliases' => '[]', 'created_at' => $this->start, 'updated_at' => $this->start];
        }
        $ids = $this->insertReturning('skills', array_values($rows));
        $this->skills = array_combine(array_keys($rows), $ids);
        $this->report('Habilidades del catálogo', count($ids));
    }

    /**
     * Alumnos con su identidad, expediente, CV y seguro. Devuelve los buscables de instituciones activas, que son
     * los únicos que una empresa puede solicitar.
     *
     * @return array<string, list<array{id: int, institution: int, created: CarbonImmutable}>> buscables por carrera
     */
    private function createStudents(array $institutions): array
    {
        $searchable = [];
        $total = 0;

        foreach ($institutions as $institutionId => $institution) {
            $count = max(1, (int) round($this->options['students'] * $this->random->getFloat(0.6, 1.4)));
            for ($offset = 0; $offset < $count; $offset += 1000) {
                $batch = [];
                for ($n = $offset; $n < min($count, $offset + 1000); $n++) {
                    $batch[] = $this->studentProfile($institutionId, $institution, $n);
                }
                $ids = $this->insertReturning('students', array_map(fn (array $item) => $item['row'], $batch));
                $this->insertStudentDetails($institutionId, $institution, $batch, $ids);

                foreach ($batch as $index => $item) {
                    if ($item['searchable'] && $institution['active']) {
                        $searchable[$item['row']['program']][] = ['id' => $ids[$index], 'institution' => $institutionId, 'created' => $item['row']['created_at']];
                    }
                }
                $total += count($batch);
            }
        }

        // Ubicación aproximada igual que StudentController::locate(): cabecera del municipio o punto del estado.
        DB::update('UPDATE students SET location = m.location FROM municipalities m WHERE students.location IS NULL AND m.code = students.municipality_code');
        foreach (MexicanState::cases() as $state) {
            [$latitude, $longitude] = $state->referencePoint();
            DB::update('UPDATE students SET location = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography
                WHERE location IS NULL AND municipality_code IS NULL AND legacy_municipality IS NOT NULL AND state_code = ?', [$longitude, $latitude, $state->value]);
        }
        $this->report('Alumnos', $total);

        return $searchable;
    }

    /** @return array{row: array<string, mixed>, searchable: bool, cv: bool, area: string, identity: array<string, string|null>} */
    private function studentProfile(int $institutionId, array $institution, int $index): array
    {
        $area = $this->weighted(SimulationCatalog::AREA_WEIGHTS);
        $created = $this->between($institution['created'], $this->now->subDay());
        $kind = $this->random->getFloat(0, 1);
        $complete = $kind < 0.70;
        $partial = ! $complete && $kind < 0.90;
        $active = $this->chance(0.95);
        $legacy = $complete && $this->chance(0.03);
        [$state, $municipality] = $this->location();
        $fourMonth = $this->chance(0.35);

        $row = [
            'institution_id' => $institutionId,
            'is_active' => $active,
            'program' => null, 'period_type' => null, 'period_number' => null, 'dual_available' => null,
            'state_code' => null, 'municipality_code' => null, 'legacy_municipality' => null, 'can_relocate' => null,
            'headline' => null,
            'created_at' => $created,
            'updated_at' => $this->between($created, $this->now),
        ];
        if ($complete || $partial) {
            $row['program'] = $this->pick(SimulationCatalog::PROGRAMS[$area]);
            $row['period_type'] = $fourMonth ? 'four_month' : 'semester';
            $row['period_number'] = $this->random->getInt(1, $fourMonth ? 11 : 9);
        }
        if ($complete) {
            $row['dual_available'] = $this->chance(0.8);
            $row['can_relocate'] = $this->chance(0.3);
            $row['state_code'] = $state;
            $row['municipality_code'] = $legacy ? null : $municipality['code'];
            $row['legacy_municipality'] = $legacy ? 'Col. '.$municipality['name'] : null;
            $row['headline'] = $this->chance(0.85) ? $this->pick(SimulationCatalog::HEADLINES[$area]) : null;
        }

        $secondSurname = $this->chance(0.9) ? $this->pick(SimulationCatalog::SURNAMES) : null;

        return [
            'row' => $row,
            'searchable' => $complete && $active,
            'cv' => $complete || ($partial && $this->chance(0.3)),
            'area' => $area,
            'identity' => [
                'enrollment_number' => sprintf('%s%02d%05d', $institution['prefix'], (int) $created->format('y'), $index + 1),
                'given_names' => $this->pick(SimulationCatalog::GIVEN_NAMES),
                'first_surname' => $this->pick(SimulationCatalog::SURNAMES),
                'second_surname' => $secondSurname,
            ],
        ];
    }

    private function insertStudentDetails(int $institutionId, array $institution, array $batch, array $ids): void
    {
        $identities = $skills = $languages = $certifications = $projects = $links = $security = [];
        $nssTaken = [];

        foreach ($batch as $index => $item) {
            $studentId = $ids[$index];
            $created = $item['row']['created_at'];
            $owner = ['student_id' => $studentId, 'institution_id' => $institutionId];
            $identities[] = [...$owner, ...$item['identity'], 'created_at' => $created, 'updated_at' => $created];

            if ($item['cv']) {
                $technical = $this->sample($this->areaSkills[$item['area']], $this->random->getInt(1, 6));
                $soft = $this->sample($this->softSkills, $this->random->getInt(0, 2));
                foreach ([...$technical, ...$soft] as $position => $slug) {
                    $skills[] = [...$owner, 'skill_id' => $this->skills[$slug], 'position' => $position];
                }

                $position = 0;
                if ($this->chance(0.3)) {
                    $languages[] = [...$owner, 'language_code' => 'es', 'level' => 7, 'position' => $position++];
                }
                if ($this->chance(0.7)) {
                    $languages[] = [...$owner, 'language_code' => 'en', 'level' => $this->weighted([1 => 15, 2 => 25, 3 => 30, 4 => 20, 5 => 8, 6 => 2]), 'position' => $position++];
                }
                if ($this->chance(0.12)) {
                    $languages[] = [...$owner, 'language_code' => $this->pick(['fr', 'de', 'pt', 'it', 'ja', 'zh']), 'level' => $this->random->getInt(1, 3), 'position' => $position];
                }

                $certificationCount = $this->weighted([0 => 55, 1 => 32, 2 => 13]);
                $pool = SimulationCatalog::CERTIFICATIONS[$item['area']];
                foreach ($this->sample($pool, $certificationCount) as $position => [$name, $issuer]) {
                    $issued = $this->between($this->now->subYears(3), $created);
                    $verified = $institution['users'] !== [] && $this->chance(0.3);
                    $certifications[] = [...$owner, 'name' => $name, 'issuer' => $issuer, 'issuer_slug' => CatalogSlug::from($issuer),
                        'issued_on' => $issued->toDateString(), 'expires_on' => $this->chance(0.3) ? $issued->addYears(2)->toDateString() : null,
                        'verified_at' => $verified ? $this->between($created, $this->now) : null,
                        'verified_by' => $verified ? $this->pick($institution['users']) : null,
                        'position' => $position, 'created_at' => $created, 'updated_at' => $created];
                }

                foreach ($this->sample(SimulationCatalog::PROJECTS[$item['area']], $this->chance(0.55) ? $this->random->getInt(1, 2) : 0) as $position => $title) {
                    $projects[] = [...$owner, 'title' => $title,
                        'description' => 'Proyecto académico desarrollado en equipo durante la carrera, con entregables evaluados por la institución.',
                        'role' => $this->pick(SimulationCatalog::ROLES), 'year' => $this->random->getInt(2023, 2026),
                        'position' => $position, 'created_at' => $created, 'updated_at' => $created];
                }

                // Enlaces ficticios: solo salen hacia la empresa por la ficha compartida (Sprint 19).
                $position = 0;
                foreach (SimulationCatalog::LINKS[$item['area']] as $kind => $url) {
                    if ($this->chance(0.4)) {
                        $links[] = [...$owner, 'kind' => $kind, 'url' => sprintf($url, $studentId),
                            'position' => $position++, 'created_at' => $created, 'updated_at' => $created];
                    }
                }
            }

            if ($this->chance(0.6)) {
                do {
                    $nss = $this->nss();
                } while (isset($nssTaken[$nss]));
                $nssTaken[$nss] = true;
                $security[] = [...$owner, 'nss' => Crypt::encryptString($nss), 'nss_hash' => SocialSecurityNumber::blindIndex($nss),
                    'insurance_type' => 'IMSS', 'insurer_name' => null, 'policy_number' => null,
                    'created_at' => $created, 'updated_at' => $created];
            } elseif ($this->chance(0.25)) {
                // Seguro distinto del IMSS (T-S8-07).
                $security[] = [...$owner, 'nss' => null, 'nss_hash' => null, 'insurance_type' => 'OTHER',
                    'insurer_name' => $this->pick(SimulationCatalog::INSURERS),
                    'policy_number' => Crypt::encryptString(sprintf('POL-%07d', $this->random->getInt(0, 9999999))),
                    'created_at' => $created, 'updated_at' => $created];
            }
        }

        $this->insertMany('student_identities', $identities);
        $this->insertMany('student_skills', $skills);
        $this->insertMany('student_languages', $languages);
        $certificationIds = $this->insertReturning('student_certifications', $certifications);
        $credentials = [];
        foreach ($certifications as $index => $certification) {
            if ($this->chance(0.4)) {
                $online = $this->chance(0.5);
                $credentials[] = ['certification_id' => $certificationIds[$index], 'student_id' => $certification['student_id'],
                    'institution_id' => $certification['institution_id'], 'credential_id' => sprintf('CRED-%08d', $certificationIds[$index]),
                    'credential_url' => $online ? sprintf('https://www.credly.com/badges/demostracion-%08d', $certificationIds[$index]) : null,
                    'verifiable' => $online, 'created_at' => $certification['created_at'], 'updated_at' => $certification['created_at']];
            }
        }
        $this->insertMany('student_certification_credentials', $credentials);
        $this->insertMany('student_projects', $projects);
        $this->insertMany('student_links', $links);
        $this->insertMany('student_social_security', $security);
    }

    /** @return array<int, array{active: bool, created: CarbonImmutable, sector: string, users: list<int>, state: string, municipality: string}> */
    private function createCompanies(array $secretaries): array
    {
        $companies = [];
        $rfcs = $names = [];
        for ($i = 1; $i <= $this->options['companies']; $i++) {
            // La de demostración es manufacturera y de las más antiguas, para que tenga historia.
            $sector = $i === 1 ? '31-33' : (string) $this->weighted(SimulationCatalog::SECTOR_WEIGHTS);
            do {
                [$state, $municipality] = $this->location();
            } while ($i === 1 && $state !== $this->options['state']);
            $created = $i === 1 ? $this->start->addDays(20) : $this->between($this->start->addDays(20), $this->now->subDays(20));
            $attempts = 0;
            do {
                $word = $this->pick($attempts++ < 50 ? SimulationCatalog::SECTOR_WORDS[$sector] ?? SimulationCatalog::COMPANY_WORDS : SimulationCatalog::COMPANY_WORDS);
                $name = $word.' '.$this->pick(SimulationCatalog::COMPANY_NAMES);
            } while (isset($names[$name]) && $attempts < 200);
            $names[$name] = true;
            do {
                $rfc = strtoupper(substr(CatalogSlug::from(str_replace(' ', '', $name)), 0, 3)).$created->format('ymd').strtoupper(substr(bin2hex($this->random->getBytes(2)), 0, 3));
                $rfc = preg_replace('/[^A-Z0-9Ñ&]/', 'X', $rfc);
            } while (isset($rfcs[$rfc]));
            $rfcs[$rfc] = true;
            $registeredBy = $this->pick($secretaries);
            $active = $this->chance(0.9);

            $id = $this->insertReturning('companies', [[
                'legal_name' => $name.', '.$this->pick(SimulationCatalog::COMPANY_SUFFIXES),
                'trade_name' => $i === 1 || $this->chance(0.7) ? $name : null,
                'rfc' => $rfc,
                'sector_code' => $sector,
                'state_code' => $state,
                'municipality_code' => $municipality['code'],
                'location' => DB::raw("(SELECT location FROM municipalities WHERE code = '{$municipality['code']}')"),
                'contact_name' => $this->personName(),
                'contact_position' => $this->chance(0.7) ? $this->pick(['Recursos Humanos', 'Jefatura de Capacitación', 'Gerencia de Planta', 'Vinculación']) : null,
                'contact_email' => sprintf('dual@empresa%03d.%s', $i, self::DOMAIN),
                'contact_phone' => $this->chance(0.6) ? sprintf('+52 722 %03d %04d', $this->random->getInt(100, 999), $this->random->getInt(0, 9999)) : null,
                'validation_reference' => $this->chance(0.5) ? sprintf('SE-2026-%04d', $i) : null,
                'is_active' => $active,
                'registered_by' => $registeredBy,
                // Empresas con su perfil capturado: su onboarding ya terminó (HU-S14-02).
                'onboarding_dismissed_at' => $created,
                'created_at' => $created,
                'updated_at' => $created,
            ]])[0];

            $users = [];
            $accounts = $this->random->getInt(1, 3);
            for ($k = 1; $k <= $accounts; $k++) {
                $users[] = $this->user($this->personName(), sprintf('empresa%03d-%d', $i, $k), 'COMPANY',
                    $created->addHours($k), ['company_id' => $id, 'created_by' => $registeredBy]);
            }
            $companies[$id] = ['active' => $active, 'created' => $created, 'sector' => $sector, 'users' => $this->insertUsers($users),
                'state' => $state, 'municipality' => $municipality['code']];
        }
        // La empresa de demostración siempre está activa.
        $first = array_key_first($companies);
        DB::table('companies')->where('id', $first)->update(['is_active' => true]);
        $companies[$first]['active'] = true;
        $this->report('Empresas', count($companies));
        $this->createInvitedCompanies($secretaries);

        return $companies;
    }

    /**
     * HU-S14-02: tres empresas recién invitadas, sin perfil ni oportunidades, para probar el alta ligera: dos con el
     * acceso pendiente (una con nombre de referencia) y una que ya entró y pospuso su perfil. No entran al reparto de
     * oportunidades ni de solicitudes.
     */
    private function createInvitedCompanies(array $secretaries): void
    {
        $invitations = [
            ['invitada1', 'Taller Norteño', null, true],
            ['invitada2', null, null, true],
            ['invitada3', null, $this->now->subDays(2), false],
        ];
        foreach ($invitations as [$local, $reference, $postponed, $pending]) {
            $registeredBy = $this->pick($secretaries);
            $created = $this->now->subDays($this->random->getInt(3, 10));
            $id = $this->insertReturning('companies', [[
                'trade_name' => $reference, 'is_active' => true, 'registered_by' => $registeredBy,
                'onboarding_dismissed_at' => $postponed, 'created_at' => $created, 'updated_at' => $created,
            ]])[0];
            // M3: sin nombre de la persona, la cuenta guarda su correo como nombre provisional.
            $this->insertUsers([$this->user($local.'@'.self::DOMAIN, $local, 'COMPANY', $created,
                ['company_id' => $id, 'created_by' => $registeredBy, 'password_setup_required' => $pending])]);
            $this->audit($registeredBy, AccountAuditEvent::COMPANY_INVITED, 'company', $id, $created);
        }
        $this->report('Empresas invitadas', count($invitations));
    }

    /** @return array<int, array{company: int, program: string, created: CarbonImmutable}> oportunidades activas de empresas activas */
    private function createOpportunities(array $companies): array
    {
        $rows = $skills = $meta = [];
        $companyIds = array_keys($companies);
        for ($i = 0; $i < $this->options['opportunities']; $i++) {
            // Cada empresa recibe al menos una antes de repartir el resto al azar,
            // y la de demostración, hasta cinco más, siempre activas.
            $extra = $i >= count($companyIds) && $i < count($companyIds) + 5;
            $companyId = $i < count($companyIds) ? $companyIds[$i] : ($extra ? $companyIds[0] : $this->pick($companyIds));
            $showcase = $companyId === $companyIds[0];
            $company = $companies[$companyId];
            $area = $this->pick(SimulationCatalog::SECTOR_AREAS[$company['sector']] ?? ['business']);
            $created = $this->between($company['created'], $this->now->subDays(5));
            $fourMonth = $this->chance(0.3);
            $language = $this->chance(0.3);
            $rows[] = [
                'company_id' => $companyId,
                'title' => $this->pick(SimulationCatalog::OPPORTUNITY_TITLES[$area]),
                'program' => $this->pick(SimulationCatalog::PROGRAMS[$area]),
                // T-S14-10: el periodo mínimo es solo un número. La misma tirada conserva la secuencia del generador.
                'period_number' => $this->random->getInt(3, $fourMonth ? 9 : 8),
                'vacancies' => $showcase ? $this->random->getInt(3, 6) : $this->weighted([1 => 30, 2 => 30, 3 => 20, 5 => 12, 10 => 8]),
                'can_relocate' => $this->chance(0.2),
                'state_code' => $company['state'],
                'municipality_code' => $company['municipality'],
                'location' => DB::raw("(SELECT location FROM municipalities WHERE code = '{$company['municipality']}')"),
                'description' => 'Participación en proyectos reales del área con acompañamiento de un mentor de la empresa y objetivos de aprendizaje acordados con la institución.',
                'language_code' => $language ? 'en' : null,
                'min_level' => $language ? $this->random->getInt(2, 5) : null,
                'is_active' => $showcase || $this->chance(0.8),
                'created_by' => $this->pick($company['users']),
                'created_at' => $created,
                'updated_at' => $created,
            ];
            $meta[] = ['area' => $area, 'company' => $companyId];
        }
        $ids = $this->insertReturning('opportunities', $rows);

        $active = [];
        foreach ($ids as $index => $id) {
            $pool = $this->areaSkills[$meta[$index]['area']];
            foreach ($this->sample($pool, $this->random->getInt(2, 5)) as $position => $slug) {
                $skills[] = ['opportunity_id' => $id, 'skill_id' => $this->skills[$slug], 'position' => $position];
            }
            if ($rows[$index]['is_active'] && $companies[$meta[$index]['company']]['active']) {
                $active[$id] = ['company' => $meta[$index]['company'], 'program' => $rows[$index]['program'], 'created' => $rows[$index]['created_at']];
            }
        }
        $this->insertMany('opportunity_skills', $skills);
        $this->report('Oportunidades', count($ids));

        return $active;
    }

    /** Solicitudes sobre perfiles buscables y oportunidades activas, sin repetir empresa, alumno y oportunidad. */
    private function createLinkages(array $students, array $institutions, array $companies, array $opportunities): void
    {
        if ($students === [] || $opportunities === []) {
            $this->report('Solicitudes de vinculación', 0);

            return;
        }
        $everyone = array_merge(...array_values($students));
        $opportunityIds = array_keys($opportunities);
        $taken = [];
        $rows = [];
        $attempts = 0;
        // Las primeras solicitudes se concentran en las cuentas de demostración, con unas en común entre las dos.
        $showcase = min(45, intdiv($this->options['linkages'], 8));
        $companyOpportunities = array_keys(array_filter($opportunities, fn (array $item) => $item['company'] === array_key_first($companies)));
        $institutionStudents = array_values(array_filter($everyone, fn (array $item) => $item['institution'] === array_key_first($institutions)));
        $accepted = [];
        $vacancies = DB::table('opportunities')->pluck('vacancies', 'id');

        while (count($rows) < $this->options['linkages'] && $attempts++ < $this->options['linkages'] * 5) {
            $index = count($rows);
            $opportunityId = $this->pick($index < $showcase && $companyOpportunities !== [] ? $companyOpportunities : $opportunityIds);
            $opportunity = $opportunities[$opportunityId];
            // El 60 % de las solicitudes busca un alumno de la misma carrera que pide la oportunidad.
            $pool = isset($students[$opportunity['program']]) && $this->chance(0.6) ? $students[$opportunity['program']] : $everyone;
            $student = $this->pick($index >= intdiv($showcase, 2) && $index < 3 * $showcase && $institutionStudents !== [] ? $institutionStudents : $pool);
            $key = $opportunity['company'].'-'.$student['id'].'-'.$opportunityId;
            if (isset($taken[$key])) {
                continue;
            }
            $taken[$key] = true;

            $status = $this->weighted(['PENDIENTE_INSTITUCION' => 34, 'ACEPTADA' => 34, 'RECHAZADA' => 14, 'CANCELADA' => 9, 'BAJA' => 9]);
            $responders = $institutions[$student['institution']]['users'];
            if ($responders === [] && in_array($status, ['ACEPTADA', 'RECHAZADA', 'BAJA'], true)) {
                $status = LinkageRequestStatus::PENDING_INSTITUTION->value;
            }
            // T-S14-11: una oportunidad nunca acepta más solicitudes que sus lugares.
            if ($status === 'ACEPTADA' && ($accepted[$opportunityId] ?? 0) >= $vacancies[$opportunityId]) {
                $status = 'RECHAZADA';
            }
            if ($status === 'ACEPTADA') {
                $accepted[$opportunityId] = ($accepted[$opportunityId] ?? 0) + 1;
            }
            $earliest = max($opportunity['created'], $student['created']);
            // Lo pendiente es reciente: una institución no deja meses sin responder.
            $created = $status === 'PENDIENTE_INSTITUCION'
                ? $this->between(max($earliest, $this->now->subDays(21)), $this->now->subHour())
                : $this->between($earliest, max($earliest, $this->now->subDays(10)));
            $answered = in_array($status, ['ACEPTADA', 'RECHAZADA', 'BAJA'], true);
            $respondedAt = $answered ? min($created->addHours($this->random->getInt(2, 24 * 7)), $this->now->subMinutes(30)) : null;
            $respondedAt = $respondedAt === null ? null : max($respondedAt, $created);
            $responder = $answered ? $this->pick($responders) : null;
            $requester = $this->pick($companies[$opportunity['company']]['users']);
            // T-S14-13: la baja la registra cualquiera de los dos lados.
            $terminated = $status === 'BAJA' ? $this->between($respondedAt, $this->now->subMinutes(20)) : null;
            $party = $terminated === null ? null : $this->pick(['COMPANY', 'INSTITUTION']);
            $responses = $status === 'RECHAZADA' ? SimulationCatalog::REJECTION_MESSAGES : SimulationCatalog::ACCEPTANCE_MESSAGES;

            $rows[] = [
                'company_id' => $opportunity['company'],
                'opportunity_id' => $opportunityId,
                'student_id' => $student['id'],
                'institution_id' => $student['institution'],
                'requested_by' => $requester,
                'message' => $this->chance(0.7) ? $this->pick(SimulationCatalog::LINKAGE_MESSAGES) : null,
                'status' => $status,
                'responded_by' => $responder,
                'responded_at' => $respondedAt,
                'response_message' => $answered && $this->chance(0.8) ? $this->pick($responses) : null,
                'terminated_at' => $terminated,
                'terminated_by' => $terminated === null ? null : ($party === 'COMPANY' ? $requester : $responder),
                'terminated_party' => $party,
                'termination_reason' => $terminated === null ? null : $this->pick(SimulationCatalog::TERMINATION_REASONS),
                'created_at' => $created,
                'updated_at' => $terminated ?? $respondedAt ?? ($status === 'CANCELADA' ? min($created->addDays(2), $this->now) : $created),
            ];
        }
        $ids = $this->insertReturning('linkage_requests', $rows);
        $this->report('Solicitudes de vinculación', count($rows));
        $this->createMessages($ids, $rows);
        $this->createDisclosures($ids, $rows);
    }

    /** Conversaciones de las vinculaciones aceptadas o dadas de baja (Sprint 13), algunas con mensajes sin leer. */
    private function createMessages(array $ids, array $rows): void
    {
        $total = 0;
        foreach ($rows as $index => $row) {
            if (! in_array($row['status'], ['ACEPTADA', 'BAJA'], true) || $this->chance(0.2)) {
                continue;
            }
            $script = $this->pick(SimulationCatalog::CONVERSATIONS);
            // Al menos un mensaje; la conversación puede ir a la mitad.
            $count = $this->random->getInt(1, count($script));
            $end = $row['terminated_at'] ?? $this->now->subMinutes(5);
            $span = max(0, min($end->getTimestamp() - $row['responded_at']->getTimestamp(), 12 * 86400));
            $messages = [];
            foreach (array_slice($script, 0, $count) as $position => [$party, $body]) {
                $messages[] = [
                    'linkage_request_id' => $ids[$index],
                    'sender_party' => $party,
                    'sender_user_id' => $party === 'COMPANY' ? $row['requested_by'] : $row['responded_by'],
                    'body' => $body,
                    'created_at' => $row['responded_at']->addSeconds(intdiv($span * ($position + 1), count($script) + 1)),
                ];
            }
            $messageIds = $this->insertReturning('linkage_messages', $messages);
            $last = end($messageIds);
            $sender = end($messages)['sender_party'];
            // Quien escribió al último ya leyó todo; el otro lado, hasta su último mensaje propio si no ha leído lo nuevo.
            $unread = $row['status'] === 'ACEPTADA' && $this->chance(0.4);
            $own = null;
            foreach ($messages as $position => $message) {
                $own = $message['sender_party'] !== $sender ? $messageIds[$position] : $own;
            }
            $other = $unread ? $own : $last;
            DB::table('linkage_requests')->where('id', $ids[$index])->update([
                'last_message_at' => end($messages)['created_at'],
                'company_last_read_message_id' => $sender === 'COMPANY' ? $last : $other,
                'institution_last_read_message_id' => $sender === 'INSTITUTION' ? $last : $other,
            ]);
            $total += count($messages);
        }
        $this->report('Mensajes de las conversaciones', $total);
    }

    /** Fichas compartidas con la empresa (Sprint 19, D1): vigentes, retiradas por la institución o por la baja. */
    private function createDisclosures(array $ids, array $rows): void
    {
        $disclosures = [];
        foreach ($rows as $index => $row) {
            if (! in_array($row['status'], ['ACEPTADA', 'BAJA'], true) || ! $this->chance(0.55)) {
                continue;
            }
            $end = $row['terminated_at'] ?? $this->now->subMinutes(5);
            $disclosed = $this->between($row['responded_at'], min($end, $row['responded_at']->addDays(5)));
            $reason = match (true) {
                $row['status'] === 'BAJA' => StudentDisclosure::REVOKED_BY_TERMINATION,
                $this->chance(0.1) => StudentDisclosure::REVOKED_BY_INSTITUTION,
                default => null,
            };
            $disclosures[] = [
                'linkage_request_id' => $ids[$index],
                'institution_id' => $row['institution_id'],
                'company_id' => $row['company_id'],
                'student_id' => $row['student_id'],
                'fields' => json_encode($this->pick([StudentDisclosure::SHAREABLE, StudentDisclosure::SHAREABLE, ['full_name'], ['full_name', 'links']])),
                'consent_confirmed_at' => $disclosed,
                'disclosed_by' => $row['responded_by'],
                'disclosed_at' => $disclosed,
                'revoked_by' => match ($reason) {
                    StudentDisclosure::REVOKED_BY_TERMINATION => $row['terminated_by'],
                    StudentDisclosure::REVOKED_BY_INSTITUTION => $row['responded_by'],
                    default => null,
                },
                'revoked_at' => match ($reason) {
                    StudentDisclosure::REVOKED_BY_TERMINATION => $row['terminated_at'],
                    StudentDisclosure::REVOKED_BY_INSTITUTION => $this->between($disclosed, $this->now),
                    default => null,
                },
                'revoked_reason' => $reason,
            ];
        }
        $this->insertMany('student_disclosures', $disclosures);
        $this->report('Fichas compartidas', count($disclosures));
    }

    /** Bitácora de cuentas y organizaciones (Sprints 14 y 16): solo los nombres de los campos, nunca sus valores. */
    private function createAuditEvents(int $admin, array $institutions, array $companies): void
    {
        $this->audit(null, AccountAuditEvent::ADMIN_BOOTSTRAPPED, 'user', $admin, $this->start->subMonth());
        foreach (['institution' => $institutions, 'company' => $companies] as $type => $organizations) {
            foreach ($organizations as $id => $organization) {
                $user = $organization['users'][0];
                if ($this->chance(0.5)) {
                    $this->audit($user, AccountAuditEvent::ORGANIZATION_PROFILE_UPDATED, $type, $id,
                        $this->between($organization['created']->addDay(), $this->now), $this->pick([['contact_phone'], ['contact_name', 'contact_position']]));
                }
                if ($this->chance(0.25)) {
                    $this->audit($user, AccountAuditEvent::PASSWORD_CHANGED, 'user', $user, $this->between($organization['created']->addDay(), $this->now));
                }
                if ($this->chance(0.15)) {
                    $this->audit($user, AccountAuditEvent::ACCOUNT_UPDATED, 'user', $user, $this->between($organization['created']->addDay(), $this->now), ['name']);
                }
            }
        }
        usort($this->auditEvents, fn (array $a, array $b) => $a['created_at'] <=> $b['created_at']);
        $this->insertMany('account_audit_events', $this->auditEvents);
        $this->report('Eventos de la bitácora', count($this->auditEvents));
    }

    /** @param  list<string>  $fields */
    private function audit(?int $actor, string $event, string $type, int $subject, CarbonImmutable $at, array $fields = []): void
    {
        $this->auditEvents[] = [
            'actor_id' => $actor,
            'actor_kind' => $actor === null ? AccountAuditEvent::ACTOR_CLI : AccountAuditEvent::ACTOR_USER,
            'event' => $event, 'subject_type' => $type, 'subject_id' => $subject,
            'changed_fields' => json_encode($fields), 'created_at' => $at,
        ];
    }

    private function user(string $name, string $local, string $role, CarbonImmutable $created, array $extra = []): array
    {
        $user = [
            'name' => $name,
            'email' => $local.'@'.self::DOMAIN,
            'password' => $this->passwordHash,
            'role' => $role,
            'is_active' => true,
            'password_setup_required' => false,
            'institution_id' => null,
            'company_id' => null,
            'created_by' => null,
            'created_at' => $created,
            'updated_at' => $created,
            ...$extra,
        ];
        // T-S19-01: el correo queda verificado al crear la contraseña desde un enlace enviado por correo.
        $user['setup_delivery'] = SetupDeliveryMethod::EMAIL->value;
        $user['email_verified_at'] = $user['password_setup_required'] ? null : $created;

        return $user;
    }

    /** @return list<int> */
    private function insertUsers(array $rows): array
    {
        return $this->insertReturning('users', $rows);
    }

    /** Estado y municipio: 85 % en el estado principal y el resto en estados vecinos. */
    private function location(): array
    {
        $state = $this->options['state'];
        if ($this->chance(0.15)) {
            $neighbors = SimulationCatalog::NEIGHBOR_STATES[$state] ?? array_values(array_diff(array_keys($this->municipalities), [$state]));
            $state = $this->pick($neighbors);
        }

        // La mayoría vive en las ciudades principales del estado, si la lista las tiene.
        $cities = SimulationCatalog::MAIN_CITIES[$state] ?? [];
        $main = array_values(array_filter($this->municipalities[$state], fn (array $item) => in_array($item['name'], $cities, true)));

        return [$state, $this->pick($main !== [] && $this->chance(0.9) ? $main : $this->municipalities[$state])];
    }

    private function personName(): string
    {
        return $this->pick(SimulationCatalog::GIVEN_NAMES).' '.$this->pick(SimulationCatalog::SURNAMES).' '.$this->pick(SimulationCatalog::SURNAMES);
    }

    /** NSS de 11 dígitos con el dígito verificador que exige SocialSecurityNumber::isValid(). */
    private function nss(): string
    {
        $base = '';
        for ($i = 0; $i < 10; $i++) {
            $base .= (string) $this->random->getInt(0, 9);
        }
        for ($digit = 0; $digit <= 9; $digit++) {
            if (SocialSecurityNumber::isValid($base.$digit)) {
                return $base.$digit;
            }
        }

        throw new \LogicException('No existe dígito verificador.');
    }

    private function chance(float $probability): bool
    {
        return $this->random->getFloat(0, 1) < $probability;
    }

    /** @template T @param list<T> $items @return T */
    private function pick(array $items): mixed
    {
        return $items[$this->random->getInt(0, count($items) - 1)];
    }

    /** Hasta $count elementos distintos de $items, en orden aleatorio. */
    private function sample(array $items, int $count): array
    {
        $count = min($count, count($items));
        if ($count <= 0) {
            return [];
        }

        return array_slice($this->random->shuffleArray(array_values($items)), 0, $count);
    }

    /** Clave elegida con probabilidad proporcional a su peso. */
    private function weighted(array $weights): string|int
    {
        $roll = $this->random->getInt(1, array_sum($weights));
        foreach ($weights as $key => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return $key;
            }
        }

        return array_key_last($weights);
    }

    private function between(CarbonImmutable $from, CarbonImmutable $to): CarbonImmutable
    {
        if ($to <= $from) {
            return $from;
        }

        return CarbonImmutable::createFromTimestamp($this->random->getInt($from->getTimestamp(), $to->getTimestamp()), 'UTC');
    }

    /** Inserción por lotes sin límite de parámetros de PostgreSQL. */
    private function insertMany(string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        foreach (array_chunk($rows, max(1, intdiv(self::MAX_PARAMETERS, count($rows[0])))) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    /** @return list<int> identificadores en el mismo orden que $rows */
    private function insertReturning(string $table, array $rows): array
    {
        $ids = [];
        if ($rows === []) {
            return $ids;
        }
        $columns = array_keys($rows[0]);
        foreach (array_chunk($rows, max(1, intdiv(self::MAX_PARAMETERS, count($columns)))) as $chunk) {
            $bindings = [];
            $values = [];
            foreach ($chunk as $row) {
                $placeholders = [];
                foreach ($columns as $column) {
                    $value = $row[$column];
                    if ($value instanceof Expression) {
                        $placeholders[] = $value->getValue(DB::connection()->getQueryGrammar());
                    } else {
                        $placeholders[] = '?';
                        $bindings[] = is_bool($value) ? ($value ? 'true' : 'false') : $value;
                    }
                }
                $values[] = '('.implode(', ', $placeholders).')';
            }
            $sql = sprintf('INSERT INTO %s (%s) VALUES %s RETURNING id', $table, implode(', ', array_map(fn ($c) => '"'.$c.'"', $columns)), implode(', ', $values));
            foreach (DB::select($sql, $bindings) as $row) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }

    private function report(string $label, int $count): void
    {
        if ($this->progress !== null) {
            ($this->progress)($label, $count);
        }
    }
}
