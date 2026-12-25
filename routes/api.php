<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\AiController;
use App\Controllers\BillingController;
use App\Controllers\BrandKitController;
use App\Controllers\ExportController;
use App\Controllers\MediaController;
use App\Controllers\NotificationController;
use App\Controllers\ProjectController;
use App\Controllers\CollaborationController;
use App\Controllers\TeamController;
use App\Controllers\TemplateController;
use App\Controllers\WorkspaceController;
use App\Core\Http\Router;

return function (Router $router): void {
    $router->group(['prefix' => '/api/v1', 'middleware' => ['auth', 'csrf', 'throttle:600,1']], function (Router $r) {
        $r->get('/me', [AuthController::class, 'me']);
        $r->post('/tokens', [AuthController::class, 'createToken']);

        $r->get('/workspaces', [WorkspaceController::class, 'index']);
        $r->post('/workspaces/{uuid}/switch', [WorkspaceController::class, 'switch']);
        $r->patch('/workspaces/{uuid}/settings', [WorkspaceController::class, 'updateSettings']);
        $r->get('/storage', [WorkspaceController::class, 'storage']);

        $r->get('/projects/{uuid}/sharing', [CollaborationController::class, 'sharing']);
        $r->patch('/projects/{uuid}/sharing', [CollaborationController::class, 'setVisibility']);
        $r->post('/projects/{uuid}/links', [CollaborationController::class, 'createLink']);
        $r->delete('/projects/{uuid}/links/{link}', [CollaborationController::class, 'revokeLink']);
        $r->post('/projects/{uuid}/collaborators', [CollaborationController::class, 'addCollaborator']);
        $r->delete('/projects/{uuid}/collaborators/{user}', [CollaborationController::class, 'removeCollaborator']);
        $r->get('/projects/{uuid}/comments', [CollaborationController::class, 'comments']);
        $r->post('/projects/{uuid}/comments', [CollaborationController::class, 'addComment']);
        $r->patch('/projects/{uuid}/comments/{comment}', [CollaborationController::class, 'updateComment']);
        $r->delete('/projects/{uuid}/comments/{comment}', [CollaborationController::class, 'deleteComment']);
        $r->get('/projects/{uuid}/activity', [CollaborationController::class, 'activity']);
        $r->post('/workspaces', [TeamController::class, 'createWorkspace']);
        $r->post('/team/invitations', [TeamController::class, 'invite']);
        $r->delete('/team/invitations/{id:\d+}', [TeamController::class, 'revoke']);
        $r->patch('/team/members/{uuid}', [TeamController::class, 'updateMember']);
        $r->delete('/team/members/{uuid}', [TeamController::class, 'removeMember']);

        $r->get('/billing/plans', [BillingController::class, 'plans']);
        $r->post('/billing/checkout', [BillingController::class, 'checkout']);
        $r->get('/billing/payments', [BillingController::class, 'payments']);
        $r->get('/billing/payments/{uuid}', [BillingController::class, 'payment']);
        $r->post('/billing/cancel', [BillingController::class, 'cancel']);
        $r->post('/billing/resume', [BillingController::class, 'resume']);

        $r->get('/projects', [ProjectController::class, 'apiIndex']);
        $r->post('/projects', [ProjectController::class, 'store']);
        $r->get('/projects/{uuid}', [ProjectController::class, 'show']);
        $r->patch('/projects/{uuid}', [ProjectController::class, 'update']);
        $r->put('/projects/{uuid}/document', [ProjectController::class, 'saveDocument']);
        $r->post('/projects/{uuid}/duplicate', [ProjectController::class, 'duplicate']);
        $r->post('/projects/{uuid}/favourite', [ProjectController::class, 'favourite']);
        $r->post('/projects/{uuid}/trash', [ProjectController::class, 'trash']);
        $r->post('/projects/{uuid}/restore', [ProjectController::class, 'restore']);
        $r->delete('/projects/{uuid}', [ProjectController::class, 'destroy']);
        $r->post('/projects/{uuid}/thumbnail', [ProjectController::class, 'uploadThumbnail']);
        $r->get('/projects/{uuid}/versions', [ProjectController::class, 'versions']);
        $r->post('/projects/{uuid}/versions/{id:\d+}/restore', [ProjectController::class, 'restoreVersion']);

        $r->get('/templates', [TemplateController::class, 'apiIndex']);
        $r->get('/template-categories', [TemplateController::class, 'categories']);
        $r->get('/templates/{uuid}', [TemplateController::class, 'show']);
        $r->get('/templates/{uuid}/document', [TemplateController::class, 'document']);
        $r->post('/templates/{uuid}/use', [TemplateController::class, 'use']);
        $r->post('/templates/{uuid}/favourite', [TemplateController::class, 'favourite']);
        $r->patch('/templates/{uuid}', [TemplateController::class, 'update']);
        $r->delete('/templates/{uuid}', [TemplateController::class, 'destroy']);
        $r->post('/templates/{uuid}/versions', [TemplateController::class, 'newVersion']);
        $r->post('/templates/{uuid}/versions/{id:\d+}/rollback', [TemplateController::class, 'rollback']);
        $r->post('/projects/{uuid}/save-as-template', [TemplateController::class, 'storeFromProject']);

        $r->get('/brand-kits', [BrandKitController::class, 'apiIndex']);
        $r->post('/brand-kits', [BrandKitController::class, 'store']);
        $r->get('/brand-kits/{uuid}', [BrandKitController::class, 'show']);
        $r->patch('/brand-kits/{uuid}', [BrandKitController::class, 'update']);
        $r->delete('/brand-kits/{uuid}', [BrandKitController::class, 'destroy']);
        $r->post('/brand-kits/{uuid}/assets', [BrandKitController::class, 'addAsset']);
        $r->delete('/brand-kits/{uuid}/assets/{media}', [BrandKitController::class, 'removeAsset']);
        $r->post('/projects/{uuid}/apply-brand', [BrandKitController::class, 'applyToProject']);

        $r->get('/ai/tasks', [AiController::class, 'tasks']);
        $r->post('/ai/generate', [AiController::class, 'generate']);
        $r->post('/ai/media', [AiController::class, 'media']);
        $r->post('/ai/projects', [AiController::class, 'createProject']);
        $r->get('/ai/requests', [AiController::class, 'history']);
        $r->get('/ai/requests/{uuid}', [AiController::class, 'show']);
        $r->get('/admin/ai-providers', [AiController::class, 'providers']);
        $r->patch('/admin/ai-providers/{slug}', [AiController::class, 'updateProvider']);

        $r->get('/exports', [ExportController::class, 'apiIndex']);
        $r->post('/projects/{uuid}/exports', [ExportController::class, 'store']);
        $r->get('/exports/{uuid}', [ExportController::class, 'show']);
        $r->post('/exports/{uuid}/cancel', [ExportController::class, 'cancel']);
        $r->post('/exports/{uuid}/retry', [ExportController::class, 'retry']);

        $r->get('/media', [MediaController::class, 'apiIndex']);
        $r->post('/media', [MediaController::class, 'upload']);
        $r->post('/media/folders', [MediaController::class, 'createFolder']);
        $r->post('/uploads', [MediaController::class, 'startUpload']);
        $r->get('/uploads/{uuid}', [MediaController::class, 'uploadStatus']);
        $r->put('/uploads/{uuid}/chunks/{index:\d+}', [MediaController::class, 'putChunk']);
        $r->post('/uploads/{uuid}/complete', [MediaController::class, 'completeUpload']);
        $r->get('/media/{uuid}', [MediaController::class, 'show']);
        $r->patch('/media/{uuid}', [MediaController::class, 'update']);
        $r->delete('/media/{uuid}', [MediaController::class, 'destroy']);

        $r->get('/notifications', [NotificationController::class, 'index']);
        $r->post('/notifications/read', [NotificationController::class, 'markRead']);
    });
};
