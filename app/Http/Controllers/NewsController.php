<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Events\NewsCreated;
use App\Http\Requests\NewsAddRequest;
use App\Http\Requests\NewsDeleteRequest;
use App\Http\Requests\NewsEditRequest;
use App\Http\Requests\NewsStoreRequest;
use App\Http\Requests\NewsUpdateRequest;
use App\Http\Resources\NewsResource;
use App\Models\News;
use App\Repositories\IndexRepository;
use App\Repositories\NewsRepository;
use App\Support\Cache\NexusCache;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Http\SafeReturnUrl;
use App\ViewModels\NewsPageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class NewsController extends BasePageController
{
    public function __construct(
        private readonly ActorContext $actor,
        private readonly ?NexusCache $cache,
        private readonly IndexRepository $indexRepository,
        private readonly NewsRepository $newsRepository,
    ) {}

    public function news(Request $request): Response|RedirectResponse|View
    {
        $baseUrl = SiteConfig::current()->basic->baseUrl();

        $action = Cast::toStr($request->input('action') ?? '');

        if ($action === 'delete') {
            if (! Permission::can(PermissionEnum::NEWS_MANAGE)) {
                return $this->abortResponse(__('news.std_error'), ('Permission denied.'));
            }

            return $this->abortResponse(__('news.std_error'), ('Permission denied.'));
        }

        if ($action === 'add') {
            if (! Permission::can(PermissionEnum::NEWS_MANAGE)) {
                return $this->abortResponse(__('news.std_error'), ('Permission denied.'));
            }

            return $this->abortResponse(__('news.std_error'), __('news.std_news_body_empty'));
        }

        if ($action === 'edit') {
            if (! Permission::can(PermissionEnum::NEWS_MANAGE)) {
                return $this->abortResponse(__('news.std_error'), ('Permission denied.'));
            }
            $newsid = Cast::toInt($request->input('newsid', 0));
            if ($newsid <= 0) {
                return $this->abortResponse(__('news.std_error'), __('news.std_invalid_news_id'));
            }

            $news = $this->newsRepository->findById($newsid);
            if (! $news) {
                return $this->abortResponse(__('news.std_error'), __('news.std_invalid_news_id').$newsid);
            }

            $newsTitle = __('news.text_edit_site_news');
            $returnto = Cast::toStr($request->input('returnto') ?? $request->headers->get('referer', ''));

            return $this->renderPage($request, 'news', true, [
                'vm' => NewsPageViewModel::fromPageData([
                    'mode' => 'edit',
                    'newsid' => $newsid,
                    'body' => $news->body ?? '',
                    'subject' => $news->title ?? '',
                    'notify' => ($news->notify ?? false) ? 'yes' : 'no',
                    'returnto' => $returnto,
                    'title' => $newsTitle,
                    'composeTitle' => $newsTitle,
                    'checked' => ($news->notify ?? false) ? ' checked' : '',
                    'actionUrl' => '/web/news/edit?newsid='.$newsid,
                ])]);
        }

        // Default: show compose form
        if (! Permission::can(PermissionEnum::NEWS_MANAGE)) {
            return $this->abortResponse(__('news.std_error'), ('Permission denied.'));
        }
        $composeTitle = __('news.text_submit_news_item');

        return $this->renderPage($request, 'news', true, [
            'vm' => NewsPageViewModel::fromPageData([
                'mode' => 'add',
                'newsid' => 0,
                'body' => '',
                'subject' => '',
                'notify' => 'no',
                'returnto' => '',
                'title' => $composeTitle,
                'composeTitle' => $composeTitle,
                'checked' => '',
                'actionUrl' => '/web/news/add',
            ])]);
    }

    /**
     * @return array<string, mixed>
     */
    public function index(Request $request): array
    {
        $perPage = Cast::toInt($request->input('limit', 20));

        $news = $this->newsRepository->paginateLatest($perPage);

        return $this->success(NewsResource::collection($news));
    }

    /**
     * @return array<string, mixed>
     */
    public function show(News $news): array
    {
        return $this->success(new NewsResource($news->load(['user'])));
    }

    /**
     * @return array<string, mixed>
     */
    public function store(NewsStoreRequest $request): array
    {
        $data = $request->validated();

        $currentUser = (array) ($this->actor->toLegacyArray());
        $data['userid'] = (int) ($this->actor->id);
        $data['added'] = now()->toDateTimeString();
        $data['notify'] = ($data['notify'] ?? 'no') === 'yes';

        $news = $this->newsRepository->store($data);
        event(new NewsCreated($news));

        $this->invalidateNewsCache();

        return $this->success(new NewsResource($news), 'News created');
    }

    /**
     * @return array<string, mixed>
     */
    public function update(NewsUpdateRequest $request, News $news): array
    {
        $data = $request->validated();

        if (isset($data['notify'])) {
            $data['notify'] = $data['notify'] === 'yes';
        }

        $news->update($data);

        $this->invalidateNewsCache();

        return $this->success(new NewsResource($news->fresh()), 'News updated');
    }

    /**
     * @return array<string, mixed>
     */
    public function destroy(News $news): array
    {
        $news->delete();

        $this->invalidateNewsCache();

        return $this->success(['success' => true], 'News deleted');
    }

    /**
     * @return array<string, mixed>
     */
    public function latest(): array
    {
        $maxNews = SiteConfig::current()->main->maxNewsNum(5);

        $items = $this->indexRepository->getLatestNews($maxNews);

        return $this->success(NewsResource::collection($items));
    }

    private function invalidateNewsCache(): void
    {
        $this->cache?->forget('recent_news', true);
        $this->indexRepository->forgetLatestNews(SiteConfig::current()->main->maxNewsNum(5));
    }

    public function newsPost(Request $request): Response|RedirectResponse|View
    {
        // Old POST /web/news?action=X callers land on the dedicated
        // endpoints — 308 replays the body unchanged.
        // Legacy callers can carry params in the URL (?action=edit&newsid=N)
        // — forward the query string so the target endpoint still sees them.
        $qs = $request->getQueryString();
        $suffix = $qs !== null && $qs !== '' ? '?'.$qs : '';

        return match (Cast::toStr($request->input('action') ?? '')) {
            'add' => redirect()->to('/web/news/add'.$suffix, 308),
            'edit' => redirect()->to('/web/news/edit'.$suffix, 308),
            'delete' => redirect()->to('/web/news/delete'.$suffix, 308),
            default => $this->news($request),
        };
    }

    public function newsAdd(NewsAddRequest $request): Response|RedirectResponse
    {
        if (! Permission::can(PermissionEnum::NEWS_MANAGE)) {
            return $this->abortResponse(__('news.std_error'), ('Permission denied.'));
        }
        // UX-audit-3 №4: empty body/subject are input-validation failures, not
        // permission denials — a full-page abort destroys the typed article.
        // Redirect back with the error flashed and the input preserved.
        $body = Cast::toStr($request->input('body', ''));
        if ($body === '') {
            return redirect()->back()->withErrors(['body' => __('news.std_news_body_empty')])->withInput();
        }
        $title = Cast::toStr($request->input('subject', ''));
        if ($title === '') {
            return redirect()->back()->withErrors(['subject' => __('news.std_news_title_empty')])->withInput();
        }
        $added = Cast::toInt($request->input('added', 0));
        if ($added <= 0) {
            $added = now()->toDateTimeString();
        }
        $notify = $request->input('notify') === 'yes';

        $currentUser = (array) ($this->actor->toLegacyArray());
        $newsId = $this->newsRepository->insertGetId([
            'userid' => (int) ($this->actor->id),
            'added' => $added,
            'body' => $body,
            'title' => $title,
            'notify' => $notify,
        ]);

        if (! $newsId) {
            return $this->abortResponse(__('news.std_error'), __('news.std_something_weird_happened'));
        }

        $this->invalidateNewsCache();

        $news = $this->newsRepository->findById($newsId);
        if (! $news) {
            return $this->abortResponse(__('news.std_error'), __('news.std_something_weird_happened'));
        }
        event(new NewsCreated($news));

        return redirect('/');
    }

    public function newsEdit(NewsEditRequest $request): Response|RedirectResponse
    {
        if (! Permission::can(PermissionEnum::NEWS_MANAGE)) {
            return $this->abortResponse(__('news.std_error'), ('Permission denied.'));
        }
        $newsid = Cast::toInt($request->input('newsid', 0));
        if ($newsid <= 0) {
            return $this->abortResponse(__('news.std_error'), __('news.std_invalid_news_id'));
        }

        $news = $this->newsRepository->findById($newsid);
        if (! $news) {
            return $this->abortResponse(__('news.std_error'), __('news.std_invalid_news_id').$newsid);
        }

        $body = Cast::toStr($request->input('body', ''));
        if ($body === '') {
            return redirect()->back()->withErrors(['body' => __('news.std_news_body_empty')])->withInput();
        }
        $title = Cast::toStr($request->input('subject', ''));
        if ($title === '') {
            return redirect()->back()->withErrors(['subject' => __('news.std_news_title_empty')])->withInput();
        }
        $notify = $request->input('notify') === 'yes';

        $this->newsRepository->updateFields($newsid, [
            'body' => $body,
            'title' => $title,
            'notify' => $notify,
        ]);

        $this->invalidateNewsCache();

        return redirect('/');
    }

    public function newsDelete(NewsDeleteRequest $request): Response|RedirectResponse
    {
        if (! Permission::can(PermissionEnum::NEWS_MANAGE)) {
            return $this->abortResponse(__('news.std_error'), ('Permission denied.'));
        }
        $newsid = Cast::toInt($request->input('newsid', 0));
        if ($newsid <= 0) {
            return $this->abortResponse(__('news.std_error'), __('news.std_invalid_news_id'));
        }

        $returnto = $request->input('returnto') !== null && $request->input('returnto') !== ''
            ? Cast::toStr($request->input('returnto'))
            : (string) $request->headers->get('referer', '');

        if (Cast::toInt($request->input('sure', 0)) !== 1) {
            $confirm = view('components.news.delete_confirm', [
                'actionUrl' => (string) url('/web/news/delete'),
                'newsid' => $newsid,
                'returnto' => $returnto,
            ])->render();

            return $this->abortResponse(__('news.std_delete_news_item'), $confirm, false);
        }

        $this->newsRepository->deleteById($newsid);
        $this->invalidateNewsCache();

        if ($returnto !== '') {
            return redirect(SafeReturnUrl::filter($returnto));
        }

        return redirect('/');
    }
}
