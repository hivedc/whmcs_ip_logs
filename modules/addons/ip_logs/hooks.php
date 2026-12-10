<?php

use WHMCS\Database\Capsule;

if (!defined('WHMCS'))
	die('You cannot access this file directly.');


// Inserts User ID, Last IP Address and Last Login Datetime to mod_ip_logs. Executes on user login.
add_hook('UserLogin', 1, function ($vars) {
    if (!isset($vars['user'])) return;

    // Handle WHMCS 8+ User object or older array structures
    $userid = is_object($vars['user']) ? $vars['user']->id : $vars['user']['id'];
    
    // Utilize WHMCS's evaluated IP rather than raw SERVER variables to bypass Cloudflare proxy issues.
    $ip = is_object($vars['user']) ? $vars['user']->last_ip : ($vars['user']['last_ip'] ?? null);
    $datetime = is_object($vars['user']) ? $vars['user']->last_login : ($vars['user']['last_login'] ?? null);

    // Fallback if the object properties happen to be empty. Use WHMCS's own IP
    // resolution (which honours the Trusted Proxies setting) rather than raw
    // CF-Connecting-IP / X-Forwarded-For headers, which any client can forge.
    if (empty($ip)) {
        if (class_exists('\\WHMCS\\Utility\\Environment\\CurrentRequest')) {
            $ip = \WHMCS\Utility\Environment\CurrentRequest::getIP();
        }
        if (empty($ip)) {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        }
    }

    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = '0.0.0.0';
    }
    
    if (empty($datetime)) {
        $datetime = date("Y-m-d H:i:s");
    }

    try {
        Capsule::table('mod_ip_logs')->insert(
            ['user_id' => $userid, 'ip' => $ip, 'login_datetime' => $datetime]
        );
    } catch (Exception $e) {
        logActivity("Client IP Logs Addon Error (UserLogin): " . $e->getMessage());
    }
});

// Delete IP logs safely when deleting a User (WHMCS 8+)
add_hook('UserDelete', 1, function($vars) {
    // Accept the user object/array or a plain ID, whichever WHMCS passes.
    $userid = 0;
    if (isset($vars['user'])) {
        $userid = is_object($vars['user']) ? $vars['user']->id : ($vars['user']['id'] ?? 0);
    } elseif (isset($vars['userid'])) {
        $userid = $vars['userid'];
    } elseif (isset($vars['user_id'])) {
        $userid = $vars['user_id'];
    }
    $userid = (int) $userid;
    if ($userid <= 0) return;

    try {
        Capsule::table('mod_ip_logs')->where('user_id', '=', $userid)->delete();
    } catch (Exception $e) {
        logActivity("Client IP Logs Addon Error (UserDelete): " . $e->getMessage());
    }
});

// Purge IP logs of users that no longer exist (deleted while the module was
// inactive, or if UserDelete did not fire), and entries older than the retention
// period ("Keep IP history (months)", default 12), so IP history is not kept forever.
add_hook('DailyCronJob', 1, function ($vars) {
    try {
        Capsule::table('mod_ip_logs')
            ->whereNotIn('user_id', function ($query) {
                $query->select('id')->from('tblusers');
            })
            ->delete();

        $months = Capsule::table('tbladdonmodules')->where('module', 'ip_logs')
            ->where('setting', 'retention_months')->value('value');
        $months = ($months === null || trim($months) === '') ? 12 : (int) $months;
        if ($months > 0) {
            $purged = Capsule::table('mod_ip_logs')
                ->where('login_datetime', '<', date('Y-m-d H:i:s', strtotime("-{$months} months")))
                ->delete();
            if ($purged) {
                logActivity("Client IP Logs: purged {$purged} login IP record(s) older than {$months} months");
            }
        }
    } catch (Exception $e) {
        logActivity("Client IP Logs Addon Error (DailyCronJob): " . $e->getMessage());
    }
});

// Display user ip history for the client on clientssummary
add_hook('AdminAreaClientSummaryPage', 1, function ($vars) {
    $userId = (int) ($vars['userid'] ?? 0);

    // Never break the client summary page over this widget (e.g. table missing).
    try {
        // Discover the Users associated with this Client (WHMCS 8+)
        // Client IDs and user IDs are separate sequences, so only include users
        // actually linked to this client (never the client ID itself).
        $authUsers = Capsule::table('tblusers_clients')
            ->where('client_id', $userId)
            ->pluck('auth_user_id')
            ->toArray();

        // Latest 200 logins, with the user who logged in.
        $ipTable = Capsule::table('mod_ip_logs as l')
            ->leftJoin('tblusers as u', 'u.id', '=', 'l.user_id')
            ->select('l.ip', 'l.login_datetime', 'u.email')
            ->whereIn('l.user_id', array_unique($authUsers))
            ->orderBy('l.login_datetime', 'desc')
            ->limit(200)
            ->get();
    } catch (\Throwable $e) {
        logActivity('Client IP Logs Addon Error (client summary): ' . $e->getMessage());
        return '';
    }

    $output = '
    <div class="clientssummarybox" id="ip-history-widget-wrapper">
        <div class="title">IP History</div>
        <input class="form-control input-sm bottom-margin-5" type="search" placeholder="Search IP History..." aria-label="Search" id="searchIpHistory">
        <div class="table-responsive" style="max-height: 200px; overflow-y: auto;">
            <table class="table table-striped table-hover table-condensed" style="margin-bottom: 0; font-size: 11px;">
                <thead>
                    <tr>
                        <th style="cursor: pointer; background: #fff; position: sticky; top: 0;" class="sortable-header">Date <i class="fas fa-sort text-muted pull-right"></i></th>
                        <th style="cursor: pointer; background: #fff; position: sticky; top: 0;" class="sortable-header">IP Address <i class="fas fa-sort text-muted pull-right"></i></th>
                        <th style="cursor: pointer; background: #fff; position: sticky; top: 0;" class="sortable-header">User <i class="fas fa-sort text-muted pull-right"></i></th>
                    </tr>
                </thead>
                <tbody id="ipHistoryTableBody">';

    if (count($ipTable) > 0) {
        foreach ($ipTable as $row) {
            $formattedDate = date("Y-m-d H:i:s", strtotime($row->login_datetime));
            $output .= '<tr>
                <td style="white-space: nowrap;">' . htmlspecialchars($formattedDate) . '</td>
                <td style="white-space: nowrap;">' . htmlspecialchars($row->ip) . '</td>
                <td style="white-space: nowrap;">' . htmlspecialchars((string) ($row->email ?? '(deleted user)')) . '</td>
            </tr>';
        }
    } else {
        $output .= '<tr><td colspan="3" class="text-center text-muted">No IP history found.</td></tr>';
    }

    $output .= '
                </tbody>
            </table>
        </div>
    </div>';

    $script = '<script>
    jQuery(document).ready(function($) {
        // Widget Layout Placement
        var widget = $("#ip-history-widget-wrapper");

        // Drop the box into whichever summary column is currently shortest so it
        // sits alongside the native boxes instead of spanning the page bottom.
        var columns = $(".clientssummarybox").not(widget).parent();
        var target = null, shortest = null;
        columns.each(function () {
            var height = $(this).outerHeight();
            if (shortest === null || height < shortest) {
                shortest = height;
                target = $(this);
            }
        });

        if (target && target.length > 0) {
            target.append(widget);
        }
        // Otherwise leave the box where WHMCS rendered it.

        // Live Search Filter
        $("#searchIpHistory").on("keyup", function() {
            var value = $(this).val().toLowerCase();
            $("#ipHistoryTableBody tr").filter(function() {
                var text = $(this).text().toLowerCase();
                $(this).toggle(text.indexOf(value) > -1);
            });
        });

        // Simple HTML Table Sorting
        $(".sortable-header").click(function(){
            var table = $(this).parents("table").eq(0);
            var tbody = table.find("tbody");
            var rows = tbody.find("tr").toArray().sort(comparer($(this).index()));
            this.asc = !this.asc;
            if (!this.asc){ rows = rows.reverse(); }
            for (var i = 0; i < rows.length; i++){ tbody.append(rows[i]); }
        });

        function comparer(index) {
            return function(a, b) {
                var valA = getCellValue(a, index), valB = getCellValue(b, index);
                return $.isNumeric(valA) && $.isNumeric(valB) ? valA - valB : valA.toString().localeCompare(valB);
            };
        }
        function getCellValue(row, index){ 
            return $(row).children("td").eq(index).text(); 
        }
    });
    </script>';
    
    return $output . $script;
});
