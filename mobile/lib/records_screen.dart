import 'package:flutter/material.dart';

import 'ppms_api.dart';
import 'production_record.dart';

class RecordsScreen extends StatefulWidget {
  const RecordsScreen({
    super.key,
    required this.session,
    required this.onSignOut,
    required this.onSessionExpired,
  });

  final PpmsSession session;
  final VoidCallback onSignOut;
  final VoidCallback onSessionExpired;

  @override
  State<RecordsScreen> createState() => _RecordsScreenState();
}

class _RecordsScreenState extends State<RecordsScreen> {
  static const _pageSize = 25;
  final _searchField = TextEditingController();
  RecordStatus _status = RecordStatus.all;
  String _search = '';
  int _page = 0;
  late Future<RecordPage> _records;

  @override
  void initState() {
    super.initState();
    _records = _fetch();
  }

  @override
  void dispose() {
    _searchField.dispose();
    super.dispose();
  }

  Future<RecordPage> _fetch() async {
    try {
      return await widget.session.records(
        start: _page * _pageSize,
        length: _pageSize,
        search: _search,
        status: _status,
      );
    } on PpmsApiException catch (error) {
      if (mounted && error.statusCode == 401) widget.onSessionExpired();
      rethrow;
    }
  }

  void _loadPage(int page) {
    setState(() {
      _page = page;
      _records = _fetch();
    });
  }

  void _applySearch() {
    FocusScope.of(context).unfocus();
    _search = _searchField.text.trim();
    _loadPage(0);
  }

  Future<void> _showDetails(ProductionRecord record) async {
    await showModalBottomSheet<void>(
      context: context,
      useSafeArea: true,
      showDragHandle: true,
      isScrollControlled: true,
      constraints: const BoxConstraints(maxWidth: 640),
      builder: (_) => _RecordDetails(
        record: record,
        session: widget.session,
        onSessionExpired: widget.onSessionExpired,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(
        title: const Text('Production records'),
        actions: [
          IconButton(
            onPressed: () => _loadPage(0),
            tooltip: 'Refresh records',
            icon: const Icon(Icons.refresh),
          ),
          PopupMenuButton<String>(
            tooltip: 'Account',
            onSelected: (_) => widget.onSignOut(),
            itemBuilder: (_) => [
              PopupMenuItem(enabled: false, child: Text(widget.session.email)),
              const PopupMenuItem(value: 'logout', child: Text('Sign out')),
            ],
          ),
        ],
      ),
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 720),
            child: Column(
              children: [
                Padding(
                  padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
                  child: Column(
                    children: [
                      TextField(
                        controller: _searchField,
                        textInputAction: TextInputAction.search,
                        onSubmitted: (_) => _applySearch(),
                        decoration: InputDecoration(
                          labelText: 'Search records',
                          suffixIcon: IconButton(
                            tooltip: 'Search',
                            onPressed: _applySearch,
                            icon: const Icon(Icons.search),
                          ),
                        ),
                      ),
                      const SizedBox(height: 10),
                      Align(
                        alignment: AlignmentDirectional.centerStart,
                        child: DropdownButton<RecordStatus>(
                          value: _status,
                          items: [
                            for (final status in RecordStatus.values)
                              DropdownMenuItem(
                                value: status,
                                child: Text(status.label),
                              ),
                          ],
                          onChanged: (status) {
                            if (status == null || status == _status) return;
                            _status = status;
                            _loadPage(0);
                          },
                        ),
                      ),
                    ],
                  ),
                ),
                Expanded(
                  child: FutureBuilder<RecordPage>(
                    future: _records,
                    builder: (context, snapshot) {
                      if (snapshot.connectionState != ConnectionState.done) {
                        return const Center(child: CircularProgressIndicator());
                      }
                      final error = snapshot.error;
                      if (error != null) {
                        return _RecordNotice(
                          message: _recordError(error),
                          onRetry: () => _loadPage(_page),
                        );
                      }
                      final result = snapshot.requireData;
                      return Column(
                        children: [
                          Expanded(
                            child: result.records.isEmpty
                                ? const _RecordNotice(
                                    message: 'No records found.',
                                  )
                                : ListView.separated(
                                    key: ValueKey((_status, _search, _page)),
                                    keyboardDismissBehavior:
                                        ScrollViewKeyboardDismissBehavior
                                            .onDrag,
                                    padding: const EdgeInsets.symmetric(
                                      horizontal: 16,
                                    ),
                                    itemCount: result.records.length,
                                    separatorBuilder: (_, _) =>
                                        const Divider(height: 1),
                                    itemBuilder: (_, index) {
                                      final record = result.records[index];
                                      return ListTile(
                                        contentPadding:
                                            const EdgeInsets.symmetric(
                                              horizontal: 4,
                                              vertical: 6,
                                            ),
                                        title: Text(
                                          record.title,
                                          style: theme.textTheme.titleMedium,
                                        ),
                                        subtitle: Text(
                                          '${record.documentNumber} · ${_displayDate(context, record.productionDate)}\n${record.status.label}',
                                        ),
                                        isThreeLine: true,
                                        trailing: const Icon(
                                          Icons.chevron_right,
                                        ),
                                        onTap: () => _showDetails(record),
                                      );
                                    },
                                  ),
                          ),
                          if (result.total > 0 || _page > 0)
                            _Pagination(
                              page: _page,
                              pageSize: _pageSize,
                              result: result,
                              onPageChanged: _loadPage,
                            ),
                        ],
                      );
                    },
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _Pagination extends StatelessWidget {
  const _Pagination({
    required this.page,
    required this.pageSize,
    required this.result,
    required this.onPageChanged,
  });

  final int page;
  final int pageSize;
  final RecordPage result;
  final ValueChanged<int> onPageChanged;

  @override
  Widget build(BuildContext context) {
    final start = page * pageSize;
    final end = start + result.records.length;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
      child: Row(
        mainAxisAlignment: MainAxisAlignment.spaceBetween,
        children: [
          Text(
            result.records.isEmpty
                ? '${result.total} records'
                : '${start + 1}–$end of ${result.total}',
          ),
          Row(
            children: [
              IconButton(
                tooltip: 'Previous page',
                onPressed: page == 0 ? null : () => onPageChanged(page - 1),
                icon: const Icon(Icons.chevron_left),
              ),
              IconButton(
                tooltip: 'Next page',
                onPressed: result.records.isEmpty || end >= result.total
                    ? null
                    : () => onPageChanged(page + 1),
                icon: const Icon(Icons.chevron_right),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _RecordDetails extends StatefulWidget {
  const _RecordDetails({
    required this.record,
    required this.session,
    required this.onSessionExpired,
  });

  final ProductionRecord record;
  final PpmsSession session;
  final VoidCallback onSessionExpired;

  @override
  State<_RecordDetails> createState() => _RecordDetailsState();
}

class _RecordDetailsState extends State<_RecordDetails> {
  late Future<ProductionRecord> _record;

  @override
  void initState() {
    super.initState();
    _record = _fetch();
  }

  Future<ProductionRecord> _fetch() async {
    try {
      return await widget.session.record(widget.record.id);
    } on PpmsApiException catch (error) {
      if (mounted && error.statusCode == 401) widget.onSessionExpired();
      rethrow;
    }
  }

  @override
  Widget build(BuildContext context) {
    return SafeArea(
      child: FutureBuilder<ProductionRecord>(
        future: _record,
        builder: (context, snapshot) {
          final waiting = snapshot.connectionState != ConnectionState.done;
          final record = waiting
              ? widget.record
              : snapshot.data ?? widget.record;
          return SingleChildScrollView(
            padding: const EdgeInsets.fromLTRB(24, 0, 24, 24),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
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
                if (waiting)
                  const LinearProgressIndicator()
                else if (snapshot.hasError)
                  _RecordNotice(
                    message: _recordError(snapshot.error!),
                    onRetry: () => setState(() => _record = _fetch()),
                  )
                else ...[
                  _detail(
                    context,
                    'Production date',
                    _displayDate(context, record.productionDate),
                  ),
                  _detail(context, 'Status', record.status.label),
                  _detail(context, 'Form revision', record.revision),
                  _detail(context, 'Record version', record.version),
                  _detail(context, 'Record ID', record.id),
                ],
              ],
            ),
          );
        },
      ),
    );
  }

  Widget _detail(BuildContext context, String label, String value) => Padding(
    padding: const EdgeInsets.only(bottom: 12),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(label, style: Theme.of(context).textTheme.labelMedium),
        SelectableText(value),
      ],
    ),
  );
}

class _RecordNotice extends StatelessWidget {
  const _RecordNotice({required this.message, this.onRetry});

  final String message;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) => Center(
    child: Padding(
      padding: const EdgeInsets.all(16),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(message, textAlign: TextAlign.center),
          if (onRetry != null)
            TextButton(onPressed: onRetry, child: const Text('Retry')),
        ],
      ),
    ),
  );
}

String _recordError(Object error) => error is PpmsApiException
    ? error.message
    : 'Could not load the record information.';

String _displayDate(BuildContext context, String date) {
  final value = DateTime.tryParse(date);
  return value == null
      ? date
      : MaterialLocalizations.of(context).formatMediumDate(value);
}
