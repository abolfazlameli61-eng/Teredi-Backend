<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Response;
use App\Core\Router;
use App\Http\AuthController;
use App\Http\AdminController;
use App\Http\MessagingController;
use App\Http\ProfileController;
use App\Http\GroupController;
use App\Http\ChannelController;
use App\Http\GroupInviteController;
use App\Http\MediaController;
use App\Http\DeviceController;
use App\Http\MessageReactionController;
use App\Http\MessagePinController;
use App\Http\MessageDiscoveryController;
use App\Http\ChatSettingsController;
use App\Http\AccountController;
use App\Http\ExtrasController;
use App\Services\AuthService;
use App\Services\MsgWaySmsProvider;

return static function (Router $router): void {
    $router->get('/health', static function (): void {
        Response::success([
            'service' => 'teredi-api',
            'status' => 'ok',
        ]);
    });

    $authController = static function (): AuthController {
        return new AuthController(
            new AuthService(Database::connection(), new MsgWaySmsProvider())
        );
    };
    $messagingController = static function (): MessagingController {
        return new MessagingController();
    };
    $profileController = static function (): ProfileController {
        return new ProfileController();
    };
    $adminController = static function (): AdminController {
        return new AdminController();
    };
    $groupController = static function (): GroupController {
        return new GroupController();
    };
    $channelController = static function (): ChannelController {
        return new ChannelController();
    };
    $groupInviteController = static function (): GroupInviteController {
        return new GroupInviteController();
    };
    $mediaController = static function (): MediaController {
        return new MediaController();
    };
    $deviceController = static function (): DeviceController {
        return new DeviceController();
    };
    $messageReactionController = static function (): MessageReactionController {
        return new MessageReactionController();
    };
    $messagePinController = static function (): MessagePinController {
        return new MessagePinController();
    };
    $messageDiscoveryController = static function (): MessageDiscoveryController {
        return new MessageDiscoveryController();
    };
    $chatSettingsController = static function (): ChatSettingsController {
        return new ChatSettingsController();
    };
    $accountController = static function (): AccountController {
        return new AccountController();
    };
    $extrasController = static function (): ExtrasController {
        return new ExtrasController();
    };

    $router->post('/auth/otp/request', static function () use ($authController): void {
        $authController()->requestOtp();
    });
    $router->post('/auth/otp/verify', static function () use ($authController): void {
        $authController()->verifyOtp();
    });
    $router->post('/auth/refresh', static function () use ($authController): void {
        $authController()->refresh();
    });
    $router->post('/auth/logout', static function () use ($authController): void {
        $authController()->logout();
    });

    // Account profile and avatar media.
    $router->get('/profile', static function () use ($profileController): void {
        $profileController()->getProfile();
    });
    $router->post('/profile/update', static function () use ($profileController): void {
        $profileController()->updateProfile();
    });
    $router->post('/profile/avatar', static function () use ($profileController): void {
        $profileController()->uploadAvatar();
    });
    $router->get('/media', static function () use ($mediaController): void {
        $mediaController()->serve();
    });
    $router->post('/media/upload', static function () use ($mediaController): void {
        $mediaController()->upload();
    });
    $router->post('/devices/push-token', static function () use ($deviceController): void {
        $deviceController()->updatePushToken();
    });

    // Account sessions, privacy, presence and typing.
    $router->get('/account/sessions', static function () use ($accountController): void { $accountController()->sessions(); });
    $router->post('/account/sessions/revoke', static function () use ($accountController): void { $accountController()->revokeSession(); });
    $router->post('/account/sessions/revoke-others', static function () use ($accountController): void { $accountController()->revokeOtherSessions(); });
    $router->get('/account/export', static function () use ($accountController): void { $accountController()->exportData(); });
    $router->get('/account/storage', static function () use ($accountController): void { $accountController()->storageUsage(); });
    $router->post('/account/delete', static function () use ($accountController): void { $accountController()->deleteAccount(); });
    $router->get('/account/privacy', static function () use ($accountController): void { $accountController()->getPrivacy(); });
    $router->post('/account/privacy', static function () use ($accountController): void { $accountController()->updatePrivacy(); });
    $router->post('/presence', static function () use ($accountController): void { $accountController()->updatePresence(); });
    $router->get('/presence', static function () use ($accountController): void { $accountController()->getPresence(); });
    $router->post('/typing', static function () use ($accountController): void { $accountController()->setTyping(); });
    $router->get('/typing', static function () use ($accountController): void { $accountController()->getTyping(); });

    // Chat and contact discovery.
    $router->get('/chats', static function () use ($messagingController): void {
        $messagingController()->listChats();
    });
    $router->post('/chats/direct', static function () use ($messagingController): void {
        $messagingController()->createDirectChat();
    });
    $router->get('/chats/saved', static function () use ($extrasController): void { $extrasController()->savedChat(); });
    $router->get('/drafts', static function () use ($extrasController): void { $extrasController()->getDraft(); });
    $router->post('/drafts', static function () use ($extrasController): void { $extrasController()->saveDraft(); });
    $router->post('/drafts/delete', static function () use ($extrasController): void { $extrasController()->deleteDraft(); });
    $router->post('/polls', static function () use ($extrasController): void { $extrasController()->createPoll(); });
    $router->get('/polls', static function () use ($extrasController): void { $extrasController()->getPoll(); });
    $router->post('/polls/vote', static function () use ($extrasController): void { $extrasController()->votePoll(); });
    $router->post('/chats/settings', static function () use ($chatSettingsController): void {
        $chatSettingsController()->update();
    });
    $router->get('/contacts', static function () use ($messagingController): void {
        $messagingController()->listContacts();
    });
    $router->get('/contacts/search', static function () use ($messagingController): void {
        $messagingController()->searchContacts();
    });
    $router->post('/contacts/add', static function () use ($messagingController): void {
        $messagingController()->addContact();
    });
    $router->post('/contacts/remove', static function () use ($messagingController): void {
        $messagingController()->removeContact();
    });
    $router->post('/contacts/block', static function () use ($messagingController): void {
        $messagingController()->setUserBlock();
    });
    $router->post('/reports', static function () use ($messagingController): void {
        $messagingController()->createReport();
    });

    // Group lifecycle and membership management.
    $router->post('/groups', static function () use ($groupController): void {
        $groupController()->create();
    });
    $router->get('/groups', static function () use ($groupController): void {
        $groupController()->details();
    });
    $router->get('/groups/members', static function () use ($groupController): void {
        $groupController()->members();
    });
    $router->post('/groups/permissions', static function () use ($groupController): void {
        $groupController()->updatePermissions();
    });
    $router->post('/groups/update', static function () use ($groupController): void {
        $groupController()->update();
    });
    $router->post('/groups/members/add', static function () use ($groupController): void {
        $groupController()->addMembers();
    });
    $router->post('/groups/members/remove', static function () use ($groupController): void {
        $groupController()->removeMember();
    });
    $router->post('/groups/members/role', static function () use ($groupController): void {
        $groupController()->setMemberRole();
    });
    $router->post('/groups/leave', static function () use ($groupController): void {
        $groupController()->leave();
    });
    $router->post('/groups/transfer-ownership', static function () use ($groupController): void {
        $groupController()->transferOwnership();
    });
    $router->post('/groups/invites', static function () use ($groupInviteController): void {
        $groupInviteController()->create();
    });
    $router->post('/groups/invites/revoke', static function () use ($groupInviteController): void {
        $groupInviteController()->revoke();
    });
    $router->post('/groups/join', static function () use ($groupInviteController): void {
        $groupInviteController()->join();
    });

    // Channel lifecycle, membership, invitations and broadcast posts.
    $router->get('/channels/search', static function () use ($channelController): void { $channelController()->searchPublic(); });
    $router->post('/channels', static function () use ($channelController): void { $channelController()->create(); });
    $router->get('/channels', static function () use ($channelController): void { $channelController()->details(); });
    $router->post('/channels/update', static function () use ($channelController): void { $channelController()->update(); });
    $router->post('/channels/join', static function () use ($channelController): void { $channelController()->join(); });
    $router->post('/channels/leave', static function () use ($channelController): void { $channelController()->leave(); });
    $router->get('/channels/members', static function () use ($channelController): void { $channelController()->members(); });
    $router->post('/channels/admins', static function () use ($channelController): void { $channelController()->setAdmin(); });
    $router->post('/channels/members/ban', static function () use ($channelController): void { $channelController()->setMemberBan(); });
    $router->post('/channels/transfer-ownership', static function () use ($channelController): void { $channelController()->transferOwnership(); });
    $router->post('/channels/invites', static function () use ($channelController): void { $channelController()->createInvite(); });
    $router->post('/channels/invites/revoke', static function () use ($channelController): void { $channelController()->revokeInvite(); });
    $router->post('/channels/invites/join', static function () use ($channelController): void { $channelController()->joinInvite(); });
    $router->get('/channels/posts', static function () use ($channelController): void { $channelController()->listPosts(); });
    $router->post('/channels/posts', static function () use ($channelController): void { $channelController()->publishPost(); });
    $router->post('/channels/posts/views', static function () use ($channelController): void { $channelController()->recordView(); });

    // Message history and write actions.
    $router->get('/messages', static function () use ($messagingController): void {
        $messagingController()->listMessages();
    });
    $router->post('/messages/send', static function () use ($messagingController): void {
        $messagingController()->sendMessage();
    });
    $router->post('/messages/edit', static function () use ($messagingController): void {
        $messagingController()->editMessage();
    });
    $router->post('/messages/delete', static function () use ($messagingController): void {
        $messagingController()->deleteMessage();
    });
    $router->post('/messages/delivered', static function () use ($messagingController): void {
        $messagingController()->markDelivered();
    });
    $router->post('/messages/read', static function () use ($messagingController): void {
        $messagingController()->markRead();
    });
    $router->get('/messages/reactions', static function () use ($messageReactionController): void {
        $messageReactionController()->getReactions();
    });
    $router->post('/messages/reactions', static function () use ($messageReactionController): void {
        $messageReactionController()->set();
    });
    $router->get('/messages/pins', static function () use ($messagePinController): void {
        $messagePinController()->getPins();
    });
    $router->post('/messages/pins', static function () use ($messagePinController): void {
        $messagePinController()->set();
    });
    $router->get('/messages/search', static function () use ($messageDiscoveryController): void {
        $messageDiscoveryController()->search();
    });
    $router->post('/messages/forward', static function () use ($messageDiscoveryController): void {
        $messageDiscoveryController()->forward();
    });

    // Protected admin API. The web client is maintained in the separate Teredi-Panel repository.
    $router->get('/admin/session', static function () use ($adminController): void {
        $adminController()->session();
    });
    $router->get('/admin/overview', static function () use ($adminController): void {
        $adminController()->overview();
    });
    $router->get('/admin/users', static function () use ($adminController): void {
        $adminController()->listUsers();
    });
    $router->post('/admin/users/ban', static function () use ($adminController): void {
        $adminController()->setUserBan();
    });
    $router->post('/admin/users/verified', static function () use ($adminController): void {
        $adminController()->setUserVerified();
    });
    $router->get('/admin/groups', static function () use ($adminController): void {
        $adminController()->listGroups();
    });
    $router->post('/admin/groups/verified', static function () use ($adminController): void {
        $adminController()->setGroupVerified();
    });
    $router->get('/admin/channels', static function () use ($adminController): void { $adminController()->listChannels(); });
    $router->post('/admin/channels/verified', static function () use ($adminController): void { $adminController()->setChannelVerified(); });
    $router->get('/admin/audit', static function () use ($adminController): void {
        $adminController()->listAudit();
    });
    $router->get('/admin/reports', static function () use ($adminController): void {
        $adminController()->listReports();
    });
    $router->post('/admin/reports/review', static function () use ($adminController): void {
        $adminController()->reviewReport();
    });
    $router->get('/admin/roles', static function () use ($adminController): void { $adminController()->listAdminRoles(); });
    $router->post('/admin/roles', static function () use ($adminController): void { $adminController()->setAdminRole(); });

    // Cursor-based event synchronization.
    $router->get('/sync', static function () use ($messagingController): void {
        $messagingController()->pullSync();
    });
};
