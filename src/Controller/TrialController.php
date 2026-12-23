<?php

namespace App\Controller;

use App\Entity\User;
use App\Payment\StripeException;
use App\Payment\Currency;
use App\Payment\Subscriptions;
use App\Quiz\QuizAccounts;
use App\Repository\DogProfileRepository;
use App\Repository\QuizSubmissionRepository;
use App\Service\DogPhotoUploader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;
use App\Security\LoginFormAuthenticator;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The free trial: the quiz and the Bowl Score are free; the recommendations, plan, coach and lessons
 * open with a month's free trial, card taken at Stripe Checkout (Subscriptions).
 *
 *  - /trial          the paywall page (signed-in members without a trial or plan land here)
 *  - /trial/start    to Stripe Checkout: for a member, or for someone fresh from the quiz (its token)
 *  - /trial/done     back from Stripe: the account is made from the quiz if needed, signed in, open
 *  - /account/billing  Stripe's customer portal (change card, cancel)
 */
final class TrialController extends AbstractController
{
    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly DogProfileRepository $dogs,
        private readonly QuizSubmissionRepository $submissions,
        private readonly QuizAccounts $accounts,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly ?DogPhotoUploader $dogPhotos = null,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir = '',
    ) {
    }

    #[Route('/trial', name: 'app_trial', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->redirectToRoute('app_login');
        }
        // Admins have access, so they'd never see this page: /trial?preview shows it to them (with the
        // sample reviews), /trial?preview=customer exactly as a customer sees it.
        $preview = $this->isGranted('ROLE_ADMIN') && $request->query->has('preview');
        $asCustomer = $preview && $request->query->get('preview') === 'customer';
        if (!$preview && $this->subscriptions->hasAccess($user, $this->isGranted('ROLE_ADMIN'))) {
            return $this->redirectToRoute('app_dashboard');
        }

        return $this->page($request, $user, $this->dogs->findForUser($user), $user->getSubscriptionStatus() !== null, $asCustomer);
    }

    /**
     * The same page for someone fresh from the quiz, before they have an account: their dog from the
     * quiz result (not saved anywhere), and "Start" sends the quiz token to Stripe Checkout like the quiz's own button.
     */
    #[Route('/trial/q/{token}', name: 'app_trial_quiz', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function quiz(Request $request, string $token): Response
    {
        if ($this->getUser() instanceof User) {
            return $this->redirectToRoute('app_trial');
        }
        $submission = $this->submissions->findByToken($token);
        if (!$submission || $submission->isExpired() || $submission->getConfirmedAt() !== null || !$this->subscriptions->isEnabled()) {
            return $this->redirectToRoute('app_quiz');
        }
        $data = array_diff_key($submission->getData(), ['_attribution' => 1, '_answers' => 1]);
        $dog = new \App\Entity\DogProfile(new User());
        $dog->fillFromQuiz($data, $submission->getLocale());

        $response = $this->page($request, null, $dog, false, true, $token);
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function page(Request $request, ?User $user, ?\App\Entity\DogProfile $dog, bool $lapsed, bool $asCustomer, ?string $quizToken = null): Response
    {
        $locale = $request->getLocale();
        $currency = Currency::of($request);
        // The dog's two weakest parts of the Bowl Score, for the "Now → Goal" card.
        $weakest = [];
        if ($dog) {
            $subs = array_filter($dog->subScores(), fn ($s) => $s['score'] < $s['max']);
            usort($subs, fn ($a, $b) => $a['percent'] <=> $b['percent']);
            $weakest = \array_slice($subs, 0, 2);
        }
        $offer = $this->subscriptions->offer($user, $currency, $locale);
        $date = new \IntlDateFormatter($locale, \IntlDateFormatter::LONG, \IntlDateFormatter::NONE);

        return $this->render('trial/index.html.twig', [
            'dog' => $dog,
            'photo' => $dog ? ($this->dogPhotos?->displayUrl($dog) ?? self::sizePhoto($dog)) : null,
            'weakest' => $weakest,
            // mode: "intro" (first month at the coupon price), "trial" (free month) or "paid".
            'mode' => $offer['mode'],
            'price' => $offer['price'],
            'perDay' => $offer['mode'] === 'intro' ? $offer['introPerDay'] : $offer['perDay'],
            'intro' => $offer['intro'],
            'fullPrice' => $offer['fullPrice'],
            'firstCharge' => $date->format($offer['next']),
            'badge' => $offer['badge'],
            'days' => $offer['days'],
            'lapsed' => $lapsed,
            'reviews' => $this->reviews($locale),
            'asCustomer' => $asCustomer,
            'quizToken' => $quizToken,
            'cards' => array_values(array_filter(['visa', 'mastercard', 'maestro'], fn ($c) => is_file($this->projectDir . "/public/images/payments/$c.svg"))),
        ]);
    }

    #[Route('/trial/start', name: 'app_trial_start', methods: ['POST'])]
    public function start(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('trial', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->subscriptions->isEnabled()) {
            return $this->redirectToRoute('app_dashboard');
        }
        $user = $this->getUser();
        $user = $user instanceof User ? $user : null;
        $submission = null;
        if ($user === null) {
            $token = (string) $request->request->get('quiz');
            $submission = preg_match('/^[a-f0-9]{64}$/', $token) ? $this->submissions->findByToken($token) : null;
            if (!$submission || $submission->isExpired()) {
                return $this->redirectToRoute('app_login');
            }
            // An account with this email exists: its owner logs in first. Otherwise anyone could type
            // someone else's email in the quiz, pay with their own card and land in that account.
            if ($this->accounts->existing($submission)) {
                $this->addFlash('info', 'You already have a ZENOO account. Log in to start your plan.');
                return $this->redirectToRoute('app_login');
            }
        }
        $token = $submission ? (string) $request->request->get('quiz') : null;
        // Back from Stripe without paying: to the page they came from.
        $back = $user ? $this->generateUrl('app_trial', [], 0) : $this->generateUrl($request->request->get('from') === 'trial' ? 'app_trial_quiz' : 'app_quiz', $request->request->get('from') === 'trial' ? ['token' => $token] : [], 0);
        try {
            $url = $this->subscriptions->checkoutUrl($user, $token, $submission?->getEmail(), $request->getLocale(), $back, Currency::of($request));
        } catch (StripeException $e) {
            $this->logger->error('Trial checkout failed: ' . $e->getMessage(), ['exception' => $e, 'stripe' => $e->getError(), 'currency' => Currency::of($request)]);
            $this->addFlash('error', 'We couldn’t open the secure checkout. Please try again in a moment.');
            return $user ? $this->redirectToRoute('app_trial') : ($request->request->get('from') === 'trial' ? $this->redirectToRoute('app_trial_quiz', ['token' => $token]) : $this->redirectToRoute('app_quiz'));
        }

        return new RedirectResponse($url, 303);
    }

    #[Route('/trial/done', name: 'app_trial_done', methods: ['GET'])]
    public function done(Request $request, Security $security): Response
    {
        try {
            $session = $this->subscriptions->stripe()->retrieveCheckoutSession((string) $request->query->get('session_id'));
        } catch (StripeException) {
            return $this->redirectToRoute($this->getUser() ? 'app_trial' : 'app_quiz');
        }
        if (($session['mode'] ?? '') !== 'subscription' || ($session['status'] ?? '') !== 'complete') {
            return $this->redirectToRoute($this->getUser() ? 'app_trial' : 'app_quiz');
        }

        [$user, $mayLogIn] = $this->accountFor($session);
        if (!$user) {
            return $this->redirectToRoute('app_login');
        }
        if (\is_string($session['subscription'] ?? null)) {
            $this->subscriptions->apply($this->subscriptions->stripe()->retrieveSubscription($session['subscription']), $user);
        }
        if ($this->getUser() !== $user) {
            if (!$mayLogIn) {
                $this->addFlash('success', $this->translator->trans($this->subscriptions->hasIntroCoupon() ? 'Your ZENOO plan has started. Log in to open everything.' : 'Your free trial has started. Log in to open everything.', [], null, $user->getLocale()));
                return $this->redirectToRoute('app_login');
            }
            $security->login($user, LoginFormAuthenticator::class, 'main');
        }
        $request->setLocale($user->getLocale());
        $this->addFlash('success', $this->translator->trans($this->subscriptions->hasIntroCoupon() ? 'Your ZENOO plan has started. Everything is open now.' : 'Your free trial has started. Everything is open now.', [], null, $user->getLocale()));

        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/account/billing', name: 'app_billing', methods: ['POST'])]
    public function billing(Request $request): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->isCsrfTokenValid('billing', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $url = $this->subscriptions->portalUrl($user, $this->generateUrl('app_account', [], 0));
        } catch (StripeException $e) {
            $this->logger->error('Billing portal failed', ['exception' => $e]);
            $url = null;
        }
        if (!$url) {
            $this->addFlash('error', 'We couldn’t open the billing page. Please try again in a moment.');
            return $this->redirectToRoute('app_account');
        }

        return new RedirectResponse($url, 303);
    }

    /**
     * The account a finished trial checkout belongs to, and whether this browser may be signed in to
     * it: the member who started it, or a new account made from their quiz (never one that already
     * existed: its owner logs in themselves).
     *
     * @return array{?User, bool}
     */
    private function accountFor(array $session): array
    {
        $meta = (array) ($session['metadata'] ?? []);
        $current = $this->getUser();
        if (!empty($meta['user_id'])) {
            return $current instanceof User && $current->getId() === (int) $meta['user_id'] ? [$current, true] : [null, false];
        }
        $submission = !empty($meta['quiz']) ? $this->submissions->findByToken((string) $meta['quiz']) : null;
        if (!$submission) {
            return [null, false];
        }
        $existing = $this->accounts->existing($submission);
        if ($existing) {
            // Made from this quiz just now by the webhook (new, never logged in): fine to sign in.
            $madeNow = $submission->getConfirmedAt() !== null && $existing->getCreatedAt() >= $submission->getCreatedAt() && $existing->getLastLoginAt() === null;
            return [$existing, $madeNow];
        }

        return [$this->accounts->createFrom($submission)[0], true];
    }

    /**
     * Reviews for the trial page (config/trial_reviews.yaml). While "public" is false they're samples
     * to see the layout: only admins see them. Put real reviews in and set "public: true".
     *
     * @return array{public: bool, items: list<array{name: string, date: string, text: string}>}
     */
    private function reviews(string $locale): array
    {
        $file = $this->projectDir . '/config/trial_reviews.yaml';
        $data = is_file($file) ? (array) Yaml::parseFile($file) : [];
        $items = (array) ($data['reviews'][$locale] ?? $data['reviews']['en'] ?? []);

        return ['public' => (bool) ($data['public'] ?? false), 'items' => array_values($items)];
    }

    /** The quiz's photo for the dog's size, for a dog with no photo of its own or of its breed. */
    private static function sizePhoto(\App\Entity\DogProfile $dog): string
    {
        $kg = (float) ($dog->get('weight_kg') ?: $dog->get('ideal_weight_kg') ?: 15);
        $size = $kg < 5 ? 'toy' : ($kg < 10 ? 'small' : ($kg < 25 ? 'medium' : ($kg < 45 ? 'large' : 'giant')));

        return '/quiz/assets/photos/mixed-' . $size . '.jpg';
    }
}
