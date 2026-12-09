<?php
/**
 * Shared helpers for guides / team_members endpoints
 */

function formatGuideRow($row) {
    return [
        'id' => (string) $row['id'],
        'name' => $row['name'],
        'title' => $row['title'],
        'category' => $row['category'],
        'bio' => $row['bio'],
        'photoUrl' => $row['photo_url'],
        'email' => $row['email'],
        'phone' => $row['phone'],
        'languages' => $row['languages'] ? explode(',', $row['languages']) : [],
        'status' => $row['status'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at']
    ];
}

function formatTeamMemberRow($row) {
    return [
        'id' => (string) $row['id'],
        'name' => $row['name'],
        'role' => $row['role'],
        'category' => $row['category'],
        'bio' => $row['bio'],
        'photoUrl' => $row['photo_url'],
        'email' => $row['email'],
        'displayOrder' => (int) $row['display_order'],
        'status' => $row['status'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at']
    ];
}
?>
