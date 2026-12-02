package dev.skynet.core.settings

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.AssistChip
import androidx.compose.material3.Card
import androidx.compose.material3.Checkbox
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.unit.dp
import dev.skynet.core.R
import dev.skynet.core.net.GoogleAccountInfo
import dev.skynet.core.net.Integration
import dev.skynet.core.net.OwntracksStatus
import dev.skynet.core.net.PreapprovalConfirmation
import dev.skynet.core.net.ToolSetting
import java.time.OffsetDateTime
import java.time.format.DateTimeFormatter
import java.time.format.FormatStyle

@Composable
private fun Section(title: String, modifier: Modifier = Modifier, content: @Composable () -> Unit) {
    Card(modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(title, style = MaterialTheme.typography.titleMedium)
            content()
        }
    }
}

/** Google accounts and which of their calendars Skynet reads. */
@Composable
fun GoogleAccountsCard(
    state: SettingsUiState,
    onAdd: () -> Unit,
    onSync: (Int) -> Unit,
    onSelect: (accountId: Int, calendarId: Int, selected: Boolean) -> Unit,
    onDisconnect: (Int) -> Unit,
) {
    var confirming by remember { mutableStateOf<GoogleAccountInfo?>(null) }
    var showRedirect by rememberSaveable { mutableStateOf(false) }

    Section(stringResource(R.string.settings_google_title)) {
        Text(stringResource(R.string.settings_google_explainer), style = MaterialTheme.typography.bodySmall)
        if (state.accounts.isEmpty()) {
            Text(stringResource(R.string.settings_google_none), style = MaterialTheme.typography.bodyMedium)
        }

        state.accounts.forEach { account ->
            HorizontalDivider()
            Row(verticalAlignment = Alignment.CenterVertically) {
                Column(Modifier.weight(1f)) {
                    Text(account.email ?: stringResource(R.string.settings_google_unnamed), style = MaterialTheme.typography.bodyLarge)
                    Text(
                        stringResource(if (account.primary) R.string.settings_google_primary else R.string.settings_google_calendars_only),
                        style = MaterialTheme.typography.bodySmall,
                    )
                    if (account.status == "reconnect_required") {
                        Text(stringResource(R.string.settings_google_reconnect), color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall)
                    }
                }
                if (state.syncing == account.id) {
                    CircularProgressIndicator(Modifier.size(20.dp), strokeWidth = 2.dp)
                } else {
                    TextButton(onClick = { onSync(account.id) }) { Text(stringResource(R.string.settings_google_sync)) }
                }
            }
            if (account.calendars.isEmpty()) {
                Text(stringResource(R.string.settings_google_no_calendars), style = MaterialTheme.typography.bodySmall)
            }
            account.calendars.forEach { calendar ->
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Checkbox(checked = calendar.selected, onCheckedChange = { onSelect(account.id, calendar.id, it) })
                    calendar.color?.let { ColorDot(it) }
                    Text(calendar.summary, Modifier.padding(start = 6.dp).weight(1f), style = MaterialTheme.typography.bodyMedium)
                }
            }
            if (!account.primary) {
                TextButton(onClick = { confirming = account }) {
                    Text(stringResource(R.string.settings_google_disconnect), color = MaterialTheme.colorScheme.error)
                }
            }
        }

        OutlinedButton(onClick = onAdd, modifier = Modifier.fillMaxWidth()) {
            Icon(Icons.Filled.Add, contentDescription = null, modifier = Modifier.padding(end = 6.dp))
            Text(stringResource(R.string.settings_google_add))
        }
        state.redirectUri?.let { uri ->
            TextButton(onClick = { showRedirect = !showRedirect }) { Text(stringResource(R.string.settings_google_redirect_toggle)) }
            if (showRedirect) {
                Text(stringResource(R.string.settings_google_redirect_help), style = MaterialTheme.typography.bodySmall)
                Text(uri, style = MaterialTheme.typography.bodySmall, fontFamily = FontFamily.Monospace)
            }
        }
    }

    confirming?.let { account ->
        AlertDialog(
            onDismissRequest = { confirming = null },
            text = { Text(stringResource(R.string.settings_google_disconnect_confirm, account.email ?: "")) },
            confirmButton = {
                TextButton(onClick = { confirming = null; onDisconnect(account.id) }) {
                    Text(stringResource(R.string.settings_google_disconnect), color = MaterialTheme.colorScheme.error)
                }
            },
            dismissButton = { TextButton(onClick = { confirming = null }) { Text(stringResource(R.string.cancel)) } },
        )
    }
}

@Composable
private fun ColorDot(hex: String) {
    val color = runCatching { Color(android.graphics.Color.parseColor(hex)) }.getOrNull() ?: return
    Box(Modifier.size(10.dp).background(color, CircleShape))
}

/** Switch tools off everywhere, and let external ones run without asking. */
@Composable
fun ToolsCard(
    tools: List<ToolSetting>,
    onEnabled: (String, Boolean) -> Unit,
    onPreapproved: (String, Boolean) -> Unit,
    confirmation: PreapprovalConfirmation? = null,
    onDismissConfirmation: () -> Unit = {},
) {
    Section(stringResource(R.string.settings_tools_title)) {
        Text(stringResource(R.string.settings_tools_explainer), style = MaterialTheme.typography.bodySmall)
        confirmation?.let { pending ->
            Card(colors = androidx.compose.material3.CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.secondaryContainer)) {
                Column(Modifier.padding(12.dp)) {
                    Text(
                        if (pending.via == "push") stringResource(R.string.settings_tools_confirm_push, pending.tool)
                        else stringResource(R.string.settings_tools_confirm_pc, pending.tool),
                        style = MaterialTheme.typography.bodyMedium,
                    )
                    TextButton(onClick = onDismissConfirmation) { Text(stringResource(R.string.settings_tools_confirm_ok)) }
                }
            }
        }
        tools.forEach { tool ->
            HorizontalDivider()
            Row(verticalAlignment = Alignment.CenterVertically) {
                Column(Modifier.weight(1f)) {
                    Text(tool.name, style = MaterialTheme.typography.bodyLarge, fontFamily = FontFamily.Monospace)
                    Text(tool.description, style = MaterialTheme.typography.bodySmall, maxLines = 2)
                    Text(effectLabel(tool.effect), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.primary)
                }
                Switch(checked = tool.enabled, onCheckedChange = { onEnabled(tool.name, it) })
            }
            if (tool.effect == "external" && tool.enabled) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Text(stringResource(R.string.settings_tools_preapproved), Modifier.weight(1f), style = MaterialTheme.typography.bodyMedium)
                    Switch(
                        checked = tool.preapproved || tool.preapprovedInEnv,
                        enabled = !tool.preapprovedInEnv,
                        onCheckedChange = { onPreapproved(tool.name, it) },
                    )
                }
            }
        }
    }
}

@Composable
private fun effectLabel(effect: String): String = stringResource(
    when (effect) {
        "external" -> R.string.settings_effect_external
        "internal" -> R.string.settings_effect_internal
        else -> R.string.settings_effect_read
    },
)

/** Location: OwnTracks posts to the PC; this sets it up in one tap. */
@Composable
fun OwntracksCard(status: OwntracksStatus?, onOpen: (String) -> Unit) {
    Section(stringResource(R.string.settings_owntracks_title)) {
        if (status == null) return@Section
        if (!status.enabled) {
            Text(stringResource(R.string.settings_owntracks_off), style = MaterialTheme.typography.bodyMedium)
            return@Section
        }
        Text(
            status.lastFixAt?.let { stringResource(R.string.settings_owntracks_last_fix, formatTime(it)) }
                ?: stringResource(R.string.settings_owntracks_no_fix),
            style = MaterialTheme.typography.bodyMedium,
        )
        Text(stringResource(R.string.settings_owntracks_stats, status.places, status.visitsLast7Days), style = MaterialTheme.typography.bodySmall)
        if (status.configLink != null) {
            OutlinedButton(onClick = { onOpen(status.configLink) }, modifier = Modifier.fillMaxWidth()) {
                Text(stringResource(R.string.settings_owntracks_configure))
            }
            Text(stringResource(R.string.settings_owntracks_configure_help), style = MaterialTheme.typography.bodySmall)
        } else {
            Text(stringResource(R.string.settings_owntracks_no_url), style = MaterialTheme.typography.bodySmall)
        }
    }
}

/** What's connected on the PC, with a shortcut where the phone can help. */
@Composable
fun IntegrationsCard(items: List<Integration>, onOpen: (String) -> Unit) {
    Section(stringResource(R.string.settings_integrations_title)) {
        items.forEach { item ->
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                Box(
                    Modifier.size(10.dp).background(
                        when (item.status) {
                            "ok" -> Color(0xFF2E7D32)
                            "error" -> MaterialTheme.colorScheme.error
                            else -> MaterialTheme.colorScheme.outline
                        },
                        CircleShape,
                    ),
                )
                Column(Modifier.weight(1f)) {
                    Text(item.name, style = MaterialTheme.typography.bodyMedium)
                    item.detail?.let { Text(it, style = MaterialTheme.typography.bodySmall) }
                }
                item.actionLink?.let { link ->
                    AssistChip(onClick = { onOpen(link) }, label = { Text(stringResource(R.string.settings_integrations_open)) })
                }
            }
        }
    }
}

private fun formatTime(iso: String): String = runCatching {
    OffsetDateTime.parse(iso).atZoneSameInstant(java.time.ZoneId.systemDefault())
        .format(DateTimeFormatter.ofLocalizedDateTime(FormatStyle.SHORT))
}.getOrDefault(iso)
