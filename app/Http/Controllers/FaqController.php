<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\Repositories\InfoRepositoryInterface;
use App\Enums\FaqType;
use App\Http\Requests\FaqActionsRequest;
use App\Http\Requests\FaqManageSubmitRequest;
use App\Http\Requests\FaqPostRequest;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Html;
use App\Support\Html\HtmlSanitizer;
use App\Support\Html\SafeHtml;
use App\Support\Locale;
use App\Support\RedisGuard;
use App\Support\RequestValues;
use App\Support\Url;
use App\Support\UserDisplay;
use App\ViewModels\FaqactionsPageViewModel;
use App\ViewModels\FaqmanagePageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class FaqController extends BasePageController
{
    private InfoRepositoryInterface $infoRepository;

    public function __construct(InfoRepositoryInterface $infoRepository)
    {
        $this->infoRepository = $infoRepository;
    }

    public function faq(Request $request): Response|RedirectResponse
    {
        $langFolder = Locale::currentLangDir('en');
        $cacheKey = "{$langFolder}_faq";

        /** @var array<int, array{items?: list<array<string, mixed>>, ...}> $categories */
        $categories = RedisGuard::remember($cacheKey, 900, function () {
            $langId = $this->infoRepository->resolveRuleLangId(Locale::guestIdWithContext());
            /** @var array<int|string, array{items?: list<array<string, mixed>>, ...}> $categories */
            $categories = $this->infoRepository->faqCategories($langId);
            foreach ($categories as &$category) {
                if (! isset($category['items']) || ! is_array($category['items'])) {
                    continue;
                }
                foreach ($category['items'] as &$item) {
                    $item['answerCleaned'] = Html::cleanListChildren(HtmlSanitizer::sanitize(
                        Cast::toStr($item['answer'] ?? null),
                    ));
                }
                unset($item);
            }
            unset($category);

            return $categories;
        });

        foreach ($categories as &$category) {
            if (! isset($category['items']) || ! is_array($category['items'])) {
                continue;
            }
            foreach ($category['items'] as &$item) {
                $item['answerHtml'] = SafeHtml::fromStaffHtml(Cast::toStr($item['answerCleaned'] ?? null));
            }
            unset($item);
        }
        unset($category);

        return response(view('faq.index', ['faqCategories' => $categories])->render());
    }

    public function faqSubmit(FaqPostRequest $request): Response|RedirectResponse
    {
        return $this->faq($request);
    }

    public function faqManage(Request $request): View|RedirectResponse|Response
    {
        $administratorClass = defined('UC_ADMINISTRATOR') ? \constant('UC_ADMINISTRATOR') : 0;
        if (UserDisplay::currentClass() < $administratorClass) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        $faqData = $this->infoRepository->faqManageData();

        return $this->renderPage($request, 'faqmanage', true, ['vm' => FaqmanagePageViewModel::fromPageData($faqData)]);
    }

    public function faqManageSubmit(FaqManageSubmitRequest $request): View|RedirectResponse|Response
    {
        return $this->faqManage($request);
    }

    public function faqActions(Request $request): View|RedirectResponse|Response
    {
        $administratorClass = defined('UC_ADMINISTRATOR') ? \constant('UC_ADMINISTRATOR') : 0;
        if (UserDisplay::currentClass() < $administratorClass) {
            return $this->abortResponse('Error', 'Only Administrators and above can modify the FAQ, sorry.');
        }

        $baseUrl = SiteConfig::current()->basic->baseUrl() ?: RequestValues::serverValue('HTTP_HOST', 'localhost');
        $redirectBase = Url::absolute($baseUrl);
        $action = Cast::toStr($request->query('action') ?? '');

        if ($action === 'delete') {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        if ($action === 'edit') {
            $id = Cast::toInt($request->query('id') ?? 0);
            $arr = $this->infoRepository->getFaqById($id);
            if ($arr === null) {
                return $this->abortResponse('Error', 'Invalid id');
            }
            $arr['question'] = htmlspecialchars(Cast::toStr($arr['question'] ?? null));
            $arr['answer'] = htmlspecialchars(Cast::toStr($arr['answer'] ?? null));

            $categories = [];
            if ($arr['type'] === FaqType::ITEM->value) {
                $categories = $this->infoRepository->getFaqCategoriesByLang(Cast::toInt($arr['lang_id'] ?? null));
            } elseif ($arr['type'] === FaqType::CATEG->value) {
                $arr['lang_name'] = $this->infoRepository->getLanguageName(Cast::toInt($arr['lang_id'] ?? null));
            }

            return $this->renderPage($request, 'faqactions', true, [
                'vm' => FaqactionsPageViewModel::fromPageData([
                    'mode' => 'edit',
                    'arr' => $arr,
                    'categories' => $categories,
                ])]);
        }

        if ($action === 'additem') {
            $inId = (int) ($request->query('inid') ?? 0);
            $langId = (int) ($request->query('langid') ?? 0);

            return $this->renderPage($request, 'faqactions', true, [
                'vm' => FaqactionsPageViewModel::fromPageData([
                    'mode' => 'additem',
                    'inid' => $inId,
                    'langid' => $langId,
                ])]);
        }

        if ($action === 'addsection') {
            $languages = Locale::languageList('rule_lang', null);
            $defLang = SiteConfig::current()->main->defaultLang();

            return $this->renderPage($request, 'faqactions', true, [
                'vm' => FaqactionsPageViewModel::fromPageData([
                    'mode' => 'addsection',
                    'languages' => $languages,
                    'deflang' => $defLang,
                ])]);
        }

        return redirect($redirectBase.'/web/faqmanage');
    }

    public function faqActionsSubmit(FaqActionsRequest $request): View|RedirectResponse|Response
    {
        $administratorClass = defined('UC_ADMINISTRATOR') ? \constant('UC_ADMINISTRATOR') : 0;
        if (UserDisplay::currentClass() < $administratorClass) {
            return $this->abortResponse('Error', 'Only Administrators and above can modify the FAQ, sorry.');
        }

        $baseUrl = SiteConfig::current()->basic->baseUrl() ?: RequestValues::serverValue('HTTP_HOST', 'localhost');
        $redirectBase = Url::absolute($baseUrl);
        $action = Cast::toStr($request->query('action') ?? '');

        if ($action === 'reorder' && $request->isMethod('post')) {
            /** @var array<int|string, int> $faqOrder */
            $faqOrder = (array) $request->post('order');
            $this->infoRepository->reorderFaq($faqOrder);

            return redirect($redirectBase.'/web/faqmanage');
        }

        if ($action === 'edititem' && $request->isMethod('post')) {
            $this->infoRepository->updateFaq(Cast::toInt($request->post('id')), [
                'question' => Cast::toStr($request->post('question')),
                'answer' => Cast::toStr($request->post('answer')),
                'flag' => Cast::toInt($request->post('flag')),
                'categ' => Cast::toInt($request->post('categ')),
            ]);

            return redirect($redirectBase.'/web/faqmanage');
        }

        if ($action === 'editsect' && $request->isMethod('post')) {
            $this->infoRepository->updateFaq(Cast::toInt($request->post('id')), [
                'question' => Cast::toStr($request->post('title')),
                'answer' => '',
                'flag' => Cast::toInt($request->post('flag')),
                'categ' => 0,
            ]);

            return redirect($redirectBase.'/web/faqmanage');
        }

        if ($action === 'delete') {
            $id = Cast::toInt($request->input('id') ?? 0);
            if ($request->input('confirm') === 'yes') {
                $this->infoRepository->deleteFaq($id);

                return redirect($redirectBase.'/web/faqmanage');
            }

            return $this->renderPage($request, 'faqactions', true, [
                'vm' => FaqactionsPageViewModel::fromPageData([
                    'mode' => 'confirm_delete',
                    'id' => $id,
                ])]);
        }

        if ($action === 'addnewitem' && $request->isMethod('post')) {
            $categ = (int) ($request->post('categ') ?? 0);
            $langId = (int) ($request->post('langid') ?? 0);
            $max = $this->infoRepository->getFaqMaxOrderAndLinkId(FaqType::ITEM->stringValue(), $langId);
            $this->infoRepository->insertFaq([
                'link_id' => $max['maxlinkid'] + 1,
                'type' => FaqType::ITEM->value,
                'lang_id' => $langId,
                'question' => Cast::toStr($request->post('question')),
                'answer' => Cast::toStr($request->post('answer')),
                'flag' => (int) ($request->post('flag') ?? 0),
                'categ' => $categ,
                'order' => $max['maxorder'] + 1,
            ]);

            return redirect($redirectBase.'/web/faqmanage');
        }

        if ($action === 'addnewsect' && $request->isMethod('post')) {
            $language = (int) ($request->post('language') ?? 0);
            $max = $this->infoRepository->getFaqMaxOrderAndLinkId(FaqType::CATEG->stringValue(), $language);
            $this->infoRepository->insertFaq([
                'link_id' => $max['maxlinkid'] + 1,
                'type' => FaqType::CATEG->value,
                'lang_id' => $language,
                'question' => Cast::toStr($request->post('title')),
                'answer' => '',
                'flag' => (int) ($request->post('flag') ?? 0),
                'categ' => 0,
                'order' => $max['maxorder'] + 1,
            ]);

            return redirect($redirectBase.'/web/faqmanage');
        }

        return $this->faqActions($request);
    }
}
