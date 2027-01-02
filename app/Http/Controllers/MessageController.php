<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\DTOs\Message\ListUnreadDto;
use App\DTOs\Message\MessageListDto;
use App\DTOs\Message\StoreMessageDto;
use App\DTOs\Message\UpdateMessageDto;
use App\Http\Requests\DeleteMailboxMessageRequest;
use App\Http\Requests\DeleteTypedMessageRequest;
use App\Http\Requests\EditMailboxesRequest;
use App\Http\Requests\MoveOrDeleteMessageRequest;
use App\Http\Requests\StoreMessageRequest;
use App\Http\Resources\MessageResource;
use App\Models\Message;
use App\Repositories\MessageRepository;
use App\Services\MessagePageService;
use App\Services\MessageService;
use App\Support\Cast;
use App\Support\MessageSubject;
use App\Support\UserDisplay;
use App\Support\Validators;
use App\ViewModels\SendmessagePageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\View\View;

class MessageController extends BasePageController
{
    private MessageRepository $repository;

    private MessageService $legacyService;

    private MessagePageService $pageService;

    public function __construct(
        MessageRepository $repository,
        MessageService $legacyService,
        MessagePageService $pageService,
        private readonly ActorContext $actor,
        private readonly UserRepositoryInterface $userRepository,
    ) {
        $this->repository = $repository;
        $this->legacyService = $legacyService;
        $this->pageService = $pageService;
    }

    public function messages(Request $request): View|RedirectResponse
    {
        $actionRedirect = $this->legacyService->handleMessagesActionPublic($request);
        if ($actionRedirect instanceof RedirectResponse) {
            return $actionRedirect;
        }

        return $this->renderPage($request, 'messages', true, [
            'vm' => $this->pageService->build($request),
        ]);
    }

    public function moveOrDelete(MoveOrDeleteMessageRequest $request): RedirectResponse
    {
        return $this->legacyService->moveOrDelete($request);
    }

    public function editMailboxes(EditMailboxesRequest $request): RedirectResponse
    {
        return $this->legacyService->editMailboxes($request);
    }

    public function deleteMailboxMessage(DeleteMailboxMessageRequest $request): RedirectResponse
    {
        return $this->legacyService->deleteMailboxMessage($request);
    }

    public function sendmessage(Request $request): Response|RedirectResponse|View
    {
        $currentUser = (array) ($this->actor->toLegacyArray());

        $receiver = Cast::toInt($request->input('receiver', 0));
        if ($receiver <= 0) {
            return $this->abortResponse(__('sendmessage.std_error'), __('sendmessage.std_permission_denied'));
        }

        $replyto = $request->input('replyto');
        if ($replyto !== null && $replyto !== '' && ! Validators::isId($replyto)) {
            return $this->abortResponse(__('sendmessage.std_error'), __('sendmessage.std_permission_denied'));
        }
        $replyto = $replyto !== null && $replyto !== '' ? Cast::toInt($replyto) : 0;

        $user = $this->userRepository->findById($receiver);
        if (! $user) {
            return $this->abortResponse(__('sendmessage.std_error'), __('sendmessage.std_no_user_id'));
        }

        $subject = '';
        $body = '';
        if ($replyto > 0) {
            $msg = $this->repository->findById($replyto);
            if (! $msg) {
                return $this->abortResponse(__('sendmessage.std_error'), __('sendmessage.std_permission_denied'));
            }
            if ((int) ($msg->receiver ?? 0) !== (int) ($this->actor->id)) {
                return $this->abortResponse(__('sendmessage.std_error'), __('sendmessage.std_permission_denied'));
            }
            $body .= ($msg->msg ?? '')."\n\n-------- [url=/userdetails?id=".$this->actor->id.']'.$this->actor->username.'[/url][i] Wrote at '.date('Y-m-d H:i:s').":[/i] --------\n";
            $subject = MessageSubject::reply((string) ($msg->subject ?? ''));
        }

        $returnto = '';
        if ($request->input('returnto') !== null && $request->input('returnto') !== '') {
            $returnto = Cast::toStr($request->input('returnto'));
        } elseif ($request->headers->get('referer') !== null) {
            $returnto = (string) $request->headers->get('referer');
        }

        $messageTo = __('sendmessage.text_message_to');
        $title = $messageTo.$user->username;
        $frameTitle = new HtmlString($messageTo.UserDisplay::username($receiver));

        return $this->renderPage($request, 'sendmessage', true, [
            'vm' => SendmessagePageViewModel::fromPageData([
                'receiver' => $receiver,
                'replyto' => $replyto,
                'subject' => $subject,
                'body' => $body,
                'returnto' => $returnto,
                'title' => $title,
                'frameTitle' => $frameTitle,
                'deleteChecked' => $this->actor->yes('deletepms'),
                'saveChecked' => $this->actor->yes('savepms'),
            ]),
            // chrome-level flag read by SiteChromeComposer from top-level view data
            'stdheadMsgalert' => false,
        ]);
    }

    public function send(StoreMessageRequest $request): Response|RedirectResponse
    {
        return $this->legacyService->takeMessage($request);
    }

    public function deleteTyped(DeleteTypedMessageRequest $request, string $type): Response|RedirectResponse
    {
        $request->merge(['type' => $type]);

        return $this->legacyService->deletemessage($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function index(Request $request): array
    {
        $dto = MessageListDto::fromRequest($request, (int) Auth::id());

        $result = $this->repository->getMailboxMessages(
            $dto->userId,
            $dto->mailbox,
            $dto->keyword,
            $dto->place,
            $dto->unread,
            $dto->offset(),
            $dto->perPage
        );

        $paginator = new LengthAwarePaginator(
            $result['messages'],
            $result['count'],
            $dto->perPage,
            $dto->page,
            ['path' => $request->url()]
        );

        return $this->success(MessageResource::collection($paginator));
    }

    /**
     * @return array<string, mixed>
     */
    public function store(Request $request): array
    {
        $message = $this->repository->store(StoreMessageDto::fromRequest($request));
        $message->load('send_user');

        return $this->success(new MessageResource($message), 'Message sent');
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Message $message): array
    {
        $userId = (int) Auth::id();

        if (! $this->repository->getMessageForUser((int) $message->id, $userId)) {
            abort(404);
        }

        if ($message->receiver == $userId && $message->unread) {
            $this->repository->markAsRead([(int) $message->id], $userId);
            $message->refresh();
        }

        $message->load('send_user');

        return $this->success(new MessageResource($message));
    }

    /**
     * @return array<string, mixed>
     */
    public function update(Request $request, Message $message): array
    {
        $userId = (int) Auth::id();

        if (! $this->repository->getMessageForUser((int) $message->id, $userId)) {
            abort(404);
        }

        $dto = UpdateMessageDto::fromRequest($request);

        if ($dto->unread !== null) {
            $this->repository->setUnreadForUser((int) $message->id, $userId, $dto->unread);
        }

        if ($dto->location !== null) {
            $this->repository->moveMessages([(int) $message->id], $userId, $dto->location);
        }

        $message->refresh()->load('send_user');

        return $this->success(new MessageResource($message));
    }

    /**
     * @return array<string, mixed>
     */
    public function destroy(Message $message): array
    {
        $userId = (int) Auth::id();
        if ($this->repository->deleteSingleMessage((int) $message->id, $userId) === null) {
            abort(404);
        }

        return $this->success(['success' => true], 'Message deleted');
    }

    /**
     * @return array<string, mixed>
     */
    public function listUnread(Request $request): array
    {
        $dto = ListUnreadDto::fromRequest($request);

        $messages = $this->repository->paginateUnread((int) Auth::id(), $dto->perPage);

        return $this->success(MessageResource::collection($messages));
    }
}
