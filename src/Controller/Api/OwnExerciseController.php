<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Exercise;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Http\ApiProblem;
use App\Http\Planning\ExerciseImageInput;
use App\Http\Planning\ExerciseInput;
use App\Repository\ExerciseRepository;
use App\Security\Voter\ExerciseVoter;
use App\Service\ExerciseImageStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * Les exercices maison, pour Kadens Plan. Le téléphone en crée un hors réseau et
 * lui donne son uuid ; l'envoi rejoué retombe dessus.
 */
#[Route('/api/exercises/{uuid}', requirements: ['uuid' => Requirement::UUID])]
final class OwnExerciseController extends AbstractController
{
    public function __construct(
        private readonly ExerciseRepository $exercises,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'api_exercise_put', methods: ['PUT'])]
    public function put(Uuid $uuid, #[MapRequestPayload] ExerciseInput $input): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $exercise = $this->exercises->findOneBy(['uuid' => $uuid]);
        if (null === $exercise) {
            // Celui d'un administrateur rejoint la bibliothèque commune, comme sur le site.
            $exercise = (new Exercise())->setUuid($uuid)->setOwner($this->isGranted('ROLE_ADMIN') ? null : $user);
            $this->em->persist($exercise);
        } else {
            $this->denyAccessUnlessGranted(ExerciseVoter::EDIT, $exercise);
        }

        $exercise->setName(trim($input->name))
            ->setNameEn(self::text($input->nameEn))
            ->setActivity(ActivityType::from($input->activity))
            ->setTargetAreas(ExerciseInput::toAreas($input->targetAreas))
            ->setPrimaryAreas(ExerciseInput::toAreas($input->primaryAreas))
            ->setDescription(self::text($input->description))
            ->setMediaUrl(self::text($input->videoUrl));
        $this->em->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Remplace l'image de couverture, les autres restent. */
    #[Route('/image', name: 'api_exercise_image_put', methods: ['PUT'])]
    public function image(Uuid $uuid, #[MapRequestPayload] ExerciseImageInput $input, ExerciseImageStorage $storage): Response
    {
        $exercise = $this->exercises->findOneBy(['uuid' => $uuid]) ?? throw $this->createNotFoundException('Exercice introuvable.');
        $this->denyAccessUnlessGranted(ExerciseVoter::EDIT, $exercise);
        $bytes = base64_decode($input->jpeg, true);
        if (false === $bytes || !$exercise->acceptsImages()) {
            return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, 'Cet exercice ne peut pas recevoir cette photo.');
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'kadens');
        file_put_contents($path, $bytes);
        try {
            // `test` : le fichier vient du corps JSON, pas d'un formulaire.
            $file = $storage->store(new UploadedFile($path, 'photo.jpg', 'image/jpeg', test: true));
        } catch (\InvalidArgumentException $refused) {
            return ApiProblem::response(Response::HTTP_UNPROCESSABLE_ENTITY, $refused->getMessage());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $images = $exercise->getImages();
        $previous = $images[0] ?? null;
        $images[0] = $file;
        $exercise->setImages($images);
        $this->em->flush();
        if (null !== $previous) {
            $storage->delete($previous);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return '' === $value ? null : $value;
    }
}
