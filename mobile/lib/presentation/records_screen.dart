import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:ppms_mobile/domain/production_record.dart';
import 'package:ppms_mobile/domain/session.dart';
import 'records_view_model.dart';

class RecordsScreen extends ConsumerStatefulWidget {
  const RecordsScreen({super.key, required this.session});
  final Session session;

  @override
  ConsumerState<RecordsScreen> createState() => _RecordsScreenState();
}

class _RecordsScreenState extends ConsumerState<RecordsScreen> {
  final _search = TextEditingController();

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final provider = recordsViewModelProvider(widget.session);
    final records = ref.watch(provider);
    final model = ref.read(provider.notifier);
    final query = model.query;

    void search() {
      FocusScope.of(context).unfocus();
      model.load(start: 0, search: _search.text.trim());
    }

    return Align(
      alignment: Alignment.topCenter,
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 720),
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
              child: TextField(
                controller: _search,
                textInputAction: TextInputAction.search,
                onSubmitted: (_) => search(),
                decoration: InputDecoration(
                  labelText: 'Search records',
                  suffixIcon: IconButton(
                    tooltip: 'Search',
                    onPressed: search,
                    icon: const Icon(Icons.search),
                  ),
                ),
              ),
            ),
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16),
              child: Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  DropdownButton<RecordStatus>(
                    value: query.status,
                    items: [
                      for (final status in RecordStatus.values)
                        DropdownMenuItem(
                          value: status,
                          child: Text(status.label),
                        ),
                    ],
                    onChanged: (status) {
                      if (status != null && status != query.status) {
                        model.load(start: 0, status: status);
                      }
                    },
                  ),
                  IconButton(
                    tooltip: 'Refresh records',
                    onPressed: () => model.load(start: 0),
                    icon: const Icon(Icons.refresh),
                  ),
                ],
              ),
            ),
            Expanded(
              child: records.when(
                loading: () => const Center(child: CircularProgressIndicator()),
                error: (error, _) =>
                    _RecordNotice(recordError(error), retry: model.load),
                data: (data) {
                  final page = data.value;
                  final end = query.start + page.records.length;
                  return Column(
                    children: [
                      if (data.cached)
                        const Padding(
                          padding: EdgeInsets.all(8),
                          child: Text('Showing records saved on this device'),
                        ),
                      Expanded(
                        child: page.records.isEmpty
                            ? const _RecordNotice('No records found.')
                            : ListView.separated(
                                key: ValueKey(query),
                                padding: const EdgeInsets.symmetric(
                                  horizontal: 16,
                                ),
                                itemCount: page.records.length,
                                separatorBuilder: (_, _) =>
                                    const Divider(height: 1),
                                itemBuilder: (context, index) {
                                  final record = page.records[index];
                                  return ListTile(
                                    contentPadding: EdgeInsets.zero,
                                    title: Text(record.title),
                                    subtitle: Text(
                                      '${record.documentNumber} · ${displayRecordDate(context, record.productionDate)}\n${record.status.label}',
                                    ),
                                    isThreeLine: true,
                                    trailing: const Icon(Icons.chevron_right),
                                    onTap: () => showModalBottomSheet<void>(
                                      context: context,
                                      useSafeArea: true,
                                      showDragHandle: true,
                                      isScrollControlled: true,
                                      constraints: const BoxConstraints(
                                        maxWidth: 640,
                                      ),
                                      builder: (_) => _RecordDetails(
                                        record: record,
                                        fetch: model.detail,
                                      ),
                                    ),
                                  );
                                },
                              ),
                      ),
                      if (page.total > 0 || query.start > 0)
                        Padding(
                          padding: const EdgeInsets.symmetric(horizontal: 16),
                          child: Row(
                            mainAxisAlignment: MainAxisAlignment.spaceBetween,
                            children: [
                              Text(
                                page.records.isEmpty
                                    ? '${page.total} records'
                                    : '${query.start + 1}–$end of ${page.total}',
                              ),
                              Row(
                                children: [
                                  IconButton(
                                    tooltip: 'Previous page',
                                    icon: const Icon(Icons.chevron_left),
                                    onPressed: query.start == 0
                                        ? null
                                        : () => model.load(
                                            start: query.start - query.length,
                                          ),
                                  ),
                                  IconButton(
                                    tooltip: 'Next page',
                                    icon: const Icon(Icons.chevron_right),
                                    onPressed:
                                        page.records.isEmpty ||
                                            end >= page.total
                                        ? null
                                        : () => model.load(start: end),
                                  ),
                                ],
                              ),
                            ],
                          ),
                        ),
                    ],
                  );
                },
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _RecordDetails extends StatefulWidget {
  const _RecordDetails({required this.record, required this.fetch});
  final ProductionRecord record;
  final Future<RecordResult<ProductionRecord>> Function(String) fetch;

  @override
  State<_RecordDetails> createState() => _RecordDetailsState();
}

class _RecordDetailsState extends State<_RecordDetails> {
  late Future<RecordResult<ProductionRecord>> _detail = widget.fetch(
    widget.record.id,
  );

  @override
  Widget build(BuildContext context) => SafeArea(
    child: FutureBuilder(
      future: _detail,
      builder: (context, snapshot) {
        final record = snapshot.data?.value ?? widget.record;
        final details = {
          'Production date': displayRecordDate(context, record.productionDate),
          'Status': record.status.label,
          'Form revision': record.revision,
          'Record version': record.version,
          'Record ID': record.id,
        };
        final sections =
            snapshot.data?.value.sections ?? const <RecordSection>[];
        return ListView(
          shrinkWrap: true,
          padding: const EdgeInsets.fromLTRB(24, 0, 24, 24),
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    record.title,
                    style: Theme.of(context).textTheme.titleLarge,
                  ),
                ),
                IconButton(
                  tooltip: 'Close record',
                  onPressed: () => Navigator.of(context).pop(),
                  icon: const Icon(Icons.close),
                ),
              ],
            ),
            Text(record.documentNumber),
            const SizedBox(height: 16),
            if (snapshot.connectionState != ConnectionState.done)
              const LinearProgressIndicator()
            else if (snapshot.hasError)
              _RecordNotice(
                recordError(snapshot.error!),
                retry: () => setState(() => _detail = widget.fetch(record.id)),
              )
            else ...[
              if (snapshot.requireData.cached) const Text('Saved copy'),
              for (final item in details.entries)
                Padding(
                  padding: const EdgeInsets.only(bottom: 10),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        item.key,
                        style: Theme.of(context).textTheme.labelMedium,
                      ),
                      SelectableText(item.value),
                    ],
                  ),
                ),
              for (final section in sections) ...[
                const Divider(),
                Text(
                  section.title,
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                for (final (index, row) in section.rows.indexed)
                  if (section.rows.length == 1)
                    _RecordFields(fields: row)
                  else
                    ExpansionTile(
                      tilePadding: EdgeInsets.zero,
                      title: Text('Row ${index + 1}'),
                      children: [_RecordFields(fields: row)],
                    ),
              ],
            ],
          ],
        );
      },
    ),
  );
}

class _RecordFields extends StatelessWidget {
  const _RecordFields({required this.fields});

  final List<RecordField> fields;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      for (final field in fields)
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 6),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(field.label, style: Theme.of(context).textTheme.labelMedium),
              SelectableText(
                field.unit == null
                    ? field.value
                    : '${field.value} ${field.unit}',
              ),
            ],
          ),
        ),
    ],
  );
}

class _RecordNotice extends StatelessWidget {
  const _RecordNotice(this.message, {this.retry});
  final String message;
  final VoidCallback? retry;

  @override
  Widget build(BuildContext context) => Center(
    child: Padding(
      padding: const EdgeInsets.all(16),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(message, textAlign: TextAlign.center),
          if (retry != null)
            TextButton(onPressed: retry, child: const Text('Retry')),
        ],
      ),
    ),
  );
}

String recordError(Object error) => error is PpmsFailure
    ? error.message
    : 'Could not read the production records.';

String displayRecordDate(BuildContext context, String date) {
  final parsed = DateTime.tryParse(date);
  return parsed == null
      ? date
      : MaterialLocalizations.of(context).formatMediumDate(parsed);
}
