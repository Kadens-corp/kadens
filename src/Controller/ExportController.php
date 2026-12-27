<?php

namespace App\Controller;

use App\Entity\PlanTemplate;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Http\XlsxResponse;
use App\Repository\PlanTemplateRepository;
use App\Repository\ScheduledWorkoutRepository;
use App\Security\Voter\PlanTemplateVoter;
use App\Security\Voter\WorkoutVoter;
use App\Service\ExcelExporter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Export Excel : sort une séance, un plan ou un planning daté en .xlsx.
 *
 * Le contrôleur reste mince : toute la mise en forme vit dans {@see ExcelExporter},
 * qui consomme lui-même {@see \App\Service\PlanFlattener} (source unique de mise à
 * plat). Ici on ne fait qu'autoriser, déléguer et streamer.
 */
#[Route('/export')]
final class ExportController extends AbstractController
{
    /** Noms de mois en français (index 1..12), cohérent avec calendrier/synthèse. */
    private const MONTH_NAMES = [
        1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
        5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
        9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre',
    ];

    public function __construct(private readonly ExcelExporter $exporter)
    {
    }

    #[Route('/workout/{id}', name: 'app_export_workout', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function workout(Workout $workout): Response
    {
        $this->denyAccessUnlessGranted(WorkoutVoter::VIEW, $workout);

        return XlsxResponse::of(
            $this->exporter->workout($workout),
            $this->filename('seance', $workout->getSlug() ?? (string) $workout->getId()),
        );
    }

    #[Route('/plan-template/{id}', name: 'app_export_plan_template', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function planTemplate(PlanTemplate $template, PlanTemplateRepository $repository): Response
    {
        $this->denyAccessUnlessGranted(PlanTemplateVoter::VIEW, $template);

        // Tout le contenu en une requête, comme la page du plan : la mise à plat
        // parcourt chaque case, chaque bloc, chaque exercice (anti-N+1).
        $loaded = $repository->findWithContent((int) $template->getId()) ?? $template;

        return XlsxResponse::of(
            $this->exporter->planTemplate($loaded),
            $this->filename('plan', $template->getSlug() ?? (string) $template->getId()),
        );
    }

    #[Route('/schedule/{year}/{month}', name: 'app_export_schedule', methods: ['GET'], requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'])]
    public function schedule(int $year, int $month, ScheduledWorkoutRepository $repository): Response
    {
        if ($month < 1 || $month > 12) {
            throw $this->createNotFoundException('Mois invalide.');
        }

        /** @var User $user */
        $user = $this->getUser();

        $first = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $last = $first->modify('last day of this month');
        $periodLabel = self::MONTH_NAMES[$month].' '.$year;

        // Le programme de chaque séance du mois en une requête. Le réalisé n'est
        // pas chargé : l'export n'en écrit rien.
        $scheduled = $repository->findWindowWithContent($user, $first, $last);
        $ratings = $repository->ratingsFor(array_map(static fn (ScheduledWorkout $s): int => (int) $s->getId(), $scheduled));

        return XlsxResponse::of(
            $this->exporter->schedule($scheduled, $periodLabel, $ratings),
            $this->filename('planning', sprintf('%04d-%02d', $year, $month)),
        );
    }

    private function filename(string $prefix, string $identifier): string
    {
        return sprintf('kadens-%s-%s.xlsx', $prefix, $identifier);
    }
}
