package dev.skynet.core.ui

import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.QrCodeScanner
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import com.journeyapps.barcodescanner.ScanContract
import com.journeyapps.barcodescanner.ScanOptions
import dev.skynet.core.R
import dev.skynet.core.session.SessionError
import dev.skynet.core.session.SessionState

/**
 * First screen of both apps: scan the QR code from `device:pair`, or paste
 * its link. The scanner (zxing) runs fully on the phone, with no Google
 * Play services.
 */
@Composable
fun PairingScreen(
    appName: String,
    state: SessionState.Unpaired,
    forLab: Boolean,
    onPair: (String) -> Unit,
    modifier: Modifier = Modifier,
) {
    var link by rememberSaveable { mutableStateOf("") }
    val scanPrompt = stringResource(R.string.pair_scan_prompt)
    val scanner = rememberLauncherForActivityResult(ScanContract()) { result ->
        result.contents?.let(onPair)
    }

    Column(
        modifier = modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(24.dp),
        verticalArrangement = Arrangement.spacedBy(16.dp),
    ) {
        Text(appName, style = MaterialTheme.typography.headlineMedium)
        Text(stringResource(R.string.pair_title), style = MaterialTheme.typography.titleLarge)
        Text(
            stringResource(if (forLab) R.string.pair_explainer_lab else R.string.pair_explainer),
            style = MaterialTheme.typography.bodyMedium,
        )

        Button(
            onClick = {
                scanner.launch(
                    ScanOptions()
                        .setDesiredBarcodeFormats(ScanOptions.QR_CODE)
                        .setPrompt(scanPrompt)
                        .setBeepEnabled(false)
                        .setOrientationLocked(true),
                )
            },
            enabled = !state.busy,
            modifier = Modifier.fillMaxWidth(),
        ) {
            Icon(Icons.Filled.QrCodeScanner, contentDescription = null, modifier = Modifier.padding(end = 8.dp))
            Text(stringResource(R.string.pair_scan))
        }

        OutlinedTextField(
            value = link,
            onValueChange = { link = it },
            label = { Text(stringResource(R.string.pair_paste_label)) },
            singleLine = true,
            enabled = !state.busy,
            modifier = Modifier.fillMaxWidth(),
        )
        OutlinedButton(
            onClick = { onPair(link) },
            enabled = !state.busy && link.isNotBlank(),
            modifier = Modifier.fillMaxWidth(),
        ) {
            Text(stringResource(R.string.pair_submit))
        }

        if (state.busy) {
            Column(horizontalAlignment = Alignment.CenterHorizontally, modifier = Modifier.fillMaxWidth()) {
                CircularProgressIndicator(modifier = Modifier.size(32.dp))
                Text(stringResource(R.string.pair_busy), style = MaterialTheme.typography.bodySmall)
            }
        }

        state.error?.let {
            Text(errorText(it), color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodyMedium)
        }
    }
}

@Composable
fun errorText(error: SessionError): String = stringResource(
    when (error) {
        SessionError.InvalidLink -> R.string.error_invalid_link
        SessionError.InvalidCode -> R.string.error_invalid_code
        SessionError.MissingScope -> R.string.error_missing_scope
        SessionError.Unreachable -> R.string.error_unreachable
        SessionError.Revoked -> R.string.error_revoked
        SessionError.Server -> R.string.error_server
    },
)
