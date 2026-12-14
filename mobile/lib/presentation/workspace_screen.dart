import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:ppms_mobile/data/providers.dart';
import 'package:ppms_mobile/domain/offline_production.dart';
import 'package:ppms_mobile/domain/session.dart';
import 'workspace_view_model.dart';

class WorkspaceScreen extends ConsumerWidget {
  const WorkspaceScreen({super.key, required this.session});
  final Session session;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final provider = workspaceViewModelProvider(session);
    final workspace = ref.watch(provider);
    final model = ref.read(provider.notifier);
    final connected = ref.watch(connectionProvider).value;
    return workspace.when(
      loading: () => const Center(child: CircularProgressIndicator()),
      error: (_, _) => Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Text('Could not open the local production workspace.'),
            TextButton(
              onPressed: () => ref.invalidate(provider),
              child: const Text('Retry'),
            ),
          ],
        ),
      ),
      data: (view) {
        final pack = view.data.pack;
        return Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 720),
            child: ListView(
              padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
              children: [
                Wrap(
                  spacing: 10,
                  runSpacing: 8,
                  children: [
                    FilledButton.icon(
                      onPressed: view.busy || connected == false
                          ? null
                          : model.prepare,
                      icon: const Icon(Icons.download_outlined),
                      label: Text(
                        pack == null
                            ? 'Prepare this device'
                            : 'Update worksheets',
                      ),
                    ),
                    OutlinedButton.icon(
                      onPressed:
                          view.busy ||
                              connected == false ||
                              view.data.queued == 0
                          ? null
                          : model.sync,
                      icon: const Icon(Icons.sync),
                      label: const Text('Sync now'),
                    ),
                  ],
                ),
                if (view.busy)
                  const Padding(
                    padding: EdgeInsets.only(top: 12),
                    child: LinearProgressIndicator(),
                  ),
                if (connected == false)
                  const Padding(
                    padding: EdgeInsets.only(top: 10),
                    child: Text('Offline. Saved worksheets are available.'),
                  ),
                if (view.message case final message?)
                  Padding(
                    padding: const EdgeInsets.only(top: 10),
                    child: Semantics(
                      liveRegion: true,
                      child: Text(
                        message,
                        style: TextStyle(
                          color: Theme.of(context).colorScheme.error,
                        ),
                      ),
                    ),
                  ),
                if (pack != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 10),
                    child: Text(
                      'Prepared ${MaterialLocalizations.of(context).formatMediumDate(pack.preparedAt)}',
                    ),
                  ),
                const SizedBox(height: 24),
                Text(
                  'Device records',
                  style: Theme.of(context).textTheme.titleLarge,
                ),
                if (view.data.drafts.isEmpty)
                  const Padding(
                    padding: EdgeInsets.symmetric(vertical: 12),
                    child: Text('No device records yet.'),
                  ),
                for (final draft in view.data.drafts)
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(draft.worksheet.title),
                    subtitle: Text('${draft.date} · ${draft.status.label}'),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () => context.push('/workspace/draft/${draft.id}'),
                  ),
                const SizedBox(height: 16),
                Text(
                  'Worksheets',
                  style: Theme.of(context).textTheme.titleLarge,
                ),
                if (pack == null)
                  const Padding(
                    padding: EdgeInsets.symmetric(vertical: 12),
                    child: Text(
                      'Download your assigned worksheets while connected to PPMS.',
                    ),
                  )
                else if (pack.forms.isEmpty)
                  const Padding(
                    padding: EdgeInsets.symmetric(vertical: 12),
                    child: Text(
                      'No published worksheets are assigned for offline work.',
                    ),
                  )
                else
                  for (final form in pack.forms)
                    ListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text(form.title),
                      subtitle: Text(
                        '${form.number} · Revision ${form.revision}',
                      ),
                      trailing: const Icon(Icons.add),
                      onTap: () => _newDraft(context, model, form),
                    ),
              ],
            ),
          ),
        );
      },
    );
  }

  Future<void> _newDraft(
    BuildContext context,
    WorkspaceViewModel model,
    Worksheet form,
  ) async {
    try {
      final draft = await model.create(form);
      if (context.mounted) context.push('/workspace/draft/${draft.id}');
    } catch (_) {
      if (context.mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Could not start this worksheet.')),
        );
      }
    }
  }
}
