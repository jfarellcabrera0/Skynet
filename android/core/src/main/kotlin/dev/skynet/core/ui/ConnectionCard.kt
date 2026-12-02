package dev.skynet.core.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.CloudDone
import androidx.compose.material.icons.filled.CloudOff
import androidx.compose.material.icons.filled.Sync
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Card
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import dev.skynet.core.R
import dev.skynet.core.session.Connection
import dev.skynet.core.session.SessionState

/** Pairing status: which PC, which device, whether it answers; unpair from here. */
@Composable
fun ConnectionCard(
    state: SessionState.Paired,
    onRefresh: () -> Unit,
    onUnpair: () -> Unit,
    modifier: Modifier = Modifier,
) {
    var confirming by remember { mutableStateOf(false) }

    Card(modifier = modifier.fillMaxWidth()) {
        Column(modifier = Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(stringResource(R.string.connection_title), style = MaterialTheme.typography.titleMedium)

            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                val (icon, label, tint) = when (state.connection) {
                    Connection.Checking -> Triple(Icons.Filled.Sync, R.string.connection_checking, MaterialTheme.colorScheme.onSurfaceVariant)
                    Connection.Online -> Triple(Icons.Filled.CloudDone, R.string.connection_online, MaterialTheme.colorScheme.primary)
                    Connection.Offline -> Triple(Icons.Filled.CloudOff, R.string.connection_offline, MaterialTheme.colorScheme.error)
                }
                Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(20.dp))
                Text(stringResource(label), color = tint)
            }

            Text(stringResource(R.string.connection_device, state.me?.device?.name ?: state.credentials.deviceName))
            Text(stringResource(R.string.connection_server, state.credentials.baseUrl), style = MaterialTheme.typography.bodySmall)
            Text(
                stringResource(R.string.connection_scopes, (state.me?.device?.scopes ?: state.credentials.scopes).joinToString(", ")),
                style = MaterialTheme.typography.bodySmall,
            )

            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedButton(onClick = onRefresh, enabled = state.connection != Connection.Checking) {
                    Text(stringResource(R.string.connection_refresh))
                }
                TextButton(onClick = { confirming = true }) {
                    Text(stringResource(R.string.connection_unpair), color = MaterialTheme.colorScheme.error)
                }
            }
        }
    }

    if (confirming) {
        AlertDialog(
            onDismissRequest = { confirming = false },
            text = { Text(stringResource(R.string.connection_unpair_confirm)) },
            confirmButton = {
                TextButton(onClick = { confirming = false; onUnpair() }) {
                    Text(stringResource(R.string.connection_unpair), color = MaterialTheme.colorScheme.error)
                }
            },
            dismissButton = {
                TextButton(onClick = { confirming = false }) { Text(stringResource(R.string.cancel)) }
            },
        )
    }
}
