import 'dart:async';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:foodex_formatting/foodex_formatting.dart';
import 'package:share_plus/share_plus.dart';

import '../../../core/auth/driver_session.dart';
import '../../../core/localization/driver_translations.dart';
import '../../../core/preview/driver_preview_context.dart';
import '../../../core/theme/foodex_theme.dart';
import '../driver_assignment_contract.dart';
import '../../wallet/driver_wallet_contract.dart';

typedef DriverActiveAssignmentCallback = Future<void> Function(
  DriverAssignment assignment,
);

typedef DriverActiveFailureCallback = Future<void> Function(
  DriverAssignment assignment, {
  String? note,
});

class DriverActiveJourneyPage extends StatefulWidget {
  const DriverActiveJourneyPage({
    super.key,
    required this.channel,
    required this.repository,
    required this.onNavigationRequested,
    required this.onFailedDeliveryRequested,
    required this.onDeliveredRequested,
    this.onSessionExpired,
    this.focusAssignmentId,
    this.initialAssignmentStatus,
    this.previewContext,
  });

  final DriverChannel channel;
  final DriverAssignmentRepository repository;
  final DriverActiveAssignmentCallback onNavigationRequested;
  final DriverActiveFailureCallback onFailedDeliveryRequested;
  final DriverActiveAssignmentCallback onDeliveredRequested;
  final VoidCallback? onSessionExpired;
  final int? focusAssignmentId;
  final String? initialAssignmentStatus;
  final DriverPreviewContext? previewContext;

  @override
  State<DriverActiveJourneyPage> createState() =>
      _DriverActiveJourneyPageState();
}

enum _DriverActiveLoadState { loading, ready, empty, error, offline }

enum _DriverDeliveryPeriod { today, all, custom }

class _DriverActiveJourneyPageState extends State<DriverActiveJourneyPage>
    with WidgetsBindingObserver {
  static const Duration _refreshInterval = Duration(seconds: 15);
  static const Set<String> _terminalStatuses = {
    'delivered',
    'failed',
    'cancelled',
    'unassigned',
    'reassigned',
  };

  _DriverActiveLoadState _state = _DriverActiveLoadState.loading;
  List<DriverAssignment> _assignments = const [];
  final Set<int> _busyAssignments = <int>{};
  String? _actionError;
  String? _staleErrorKey;
  DateTime? _lastSuccessfulAt;
  Timer? _refreshTimer;
  bool _loadInFlight = false;
  bool _focusedAssignmentOpened = false;
  _DriverDeliveryPeriod _period = _DriverDeliveryPeriod.today;
  DateTimeRange? _dateRange;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    if (widget.channel == DriverChannel.b2b ||
        widget.focusAssignmentId != null) {
      _period = _DriverDeliveryPeriod.all;
    }
    _load();
    _startLiveRefresh();
  }

  @override
  void didUpdateWidget(covariant DriverActiveJourneyPage oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.channel != widget.channel ||
        oldWidget.focusAssignmentId != widget.focusAssignmentId ||
        oldWidget.initialAssignmentStatus != widget.initialAssignmentStatus) {
      // A retained widget state must not reuse the previous driver's date
      // filter, assignments, or focused assignment across channel switches.
      _period = widget.channel == DriverChannel.b2b ||
              widget.focusAssignmentId != null
          ? _DriverDeliveryPeriod.all
          : _DriverDeliveryPeriod.today;
      _dateRange = null;
      _assignments = const [];
      _state = _DriverActiveLoadState.loading;
      _focusedAssignmentOpened = false;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) unawaited(_load());
      });
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      unawaited(_load(silent: _assignments.isNotEmpty));
      _startLiveRefresh();
      return;
    }

    _stopLiveRefresh();
  }

  void _startLiveRefresh() {
    _refreshTimer?.cancel();
    _refreshTimer = Timer.periodic(_refreshInterval, (_) {
      if (!mounted ||
          _loadInFlight ||
          _busyAssignments.isNotEmpty ||
          _state == _DriverActiveLoadState.loading) {
        return;
      }
      unawaited(_load(silent: true));
    });
  }

  void _stopLiveRefresh() {
    _refreshTimer?.cancel();
    _refreshTimer = null;
  }

  @override
  void dispose() {
    _stopLiveRefresh();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  bool _allows(DriverAssignment assignment, String status) =>
      assignment.availableStatuses.contains(status);

  Future<void> _load({bool silent = false}) async {
    if (_loadInFlight) return;
    _loadInFlight = true;

    if (mounted && !silent) {
      setState(() {
        _state = _DriverActiveLoadState.loading;
        _actionError = null;
      });
    }

    try {
      final rows = await widget.repository.list(widget.channel);
      if (!mounted) return;

      final visible =
          rows.where((row) => row.channel == widget.channel).where((row) {
        final preview = widget.previewContext;
        return preview == null ||
            preview.allowsAssignment(
              assignmentChannel: row.channel,
              assignmentStoreId: row.storeId,
            );
      }).where((row) {
        final focusAssignmentId = widget.focusAssignmentId;
        if (focusAssignmentId != null) {
          return row.id == focusAssignmentId;
        }

        final status = widget.initialAssignmentStatus;
        if (status != null && status.trim().isNotEmpty) {
          return row.status == status;
        }

        return !_terminalStatuses.contains(row.status);
      }).toList(growable: false);

      setState(() {
        _assignments = visible;
        _state = visible.isEmpty
            ? _DriverActiveLoadState.empty
            : _DriverActiveLoadState.ready;
        _staleErrorKey = null;
        _lastSuccessfulAt = DateTime.now();
      });
      _openFocusedAssignmentIfNeeded();
    } on DriverSessionExpiredException {
      widget.onSessionExpired?.call();
      if (mounted && widget.onSessionExpired == null) {
        setState(() => _state = _DriverActiveLoadState.error);
      }
    } on DriverOfflineException {
      if (mounted) {
        setState(() {
          if (silent && _assignments.isNotEmpty) {
            _staleErrorKey = 'driver.offline';
            _state = _DriverActiveLoadState.ready;
          } else {
            _state = _DriverActiveLoadState.offline;
          }
        });
      }
    } catch (_) {
      if (mounted) {
        setState(() {
          if (silent && _assignments.isNotEmpty) {
            _staleErrorKey = 'driver.error';
            _state = _DriverActiveLoadState.ready;
          } else {
            _state = _DriverActiveLoadState.error;
          }
        });
      }
    } finally {
      _loadInFlight = false;
    }
  }

  void _openFocusedAssignmentIfNeeded() {
    final focusAssignmentId = widget.focusAssignmentId;
    if (focusAssignmentId == null ||
        _focusedAssignmentOpened ||
        _assignments.isEmpty) {
      return;
    }

    final assignment = _assignments.firstWhere(
      (row) => row.id == focusAssignmentId,
      orElse: () => _assignments.first,
    );
    _focusedAssignmentOpened = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) {
        _showDetail(assignment);
      }
    });
  }

  Future<void> _transition(
    DriverAssignment assignment,
    String status, {
    String? note,
  }) async {
    if (!_allows(assignment, status) ||
        _busyAssignments.contains(assignment.id)) {
      return;
    }
    if (widget.previewContext != null &&
        !widget.previewContext!.mutationsAllowed) {
      setState(() {
        _actionError = context.tr('driver.preview.mutation_blocked');
      });
      return;
    }

    setState(() {
      _busyAssignments.add(assignment.id);
      _actionError = null;
    });

    try {
      await widget.repository.transition(
        assignment.id,
        widget.channel,
        status,
        note: note,
      );
      await _load();
    } on DriverSessionExpiredException {
      widget.onSessionExpired?.call();
    } on DriverOfflineException {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.offline'));
      }
    } catch (_) {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.error'));
      }
    } finally {
      if (mounted) {
        setState(() => _busyAssignments.remove(assignment.id));
      }
    }
  }

  Future<void> _receiveOrder(DriverAssignment assignment) async {
    if (!_allows(assignment, 'picked_up') ||
        _busyAssignments.contains(assignment.id)) {
      return;
    }
    if (widget.previewContext != null &&
        !widget.previewContext!.mutationsAllowed) {
      setState(() {
        _actionError = context.tr('driver.preview.mutation_blocked');
      });
      return;
    }

    setState(() {
      _busyAssignments.add(assignment.id);
      _actionError = null;
    });

    try {
      await widget.repository.transition(
        assignment.id,
        widget.channel,
        'picked_up',
      );
      await widget.repository.transition(
        assignment.id,
        widget.channel,
        'out_for_delivery',
      );
      await _load();
    } on DriverSessionExpiredException {
      widget.onSessionExpired?.call();
    } on DriverOfflineException {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.offline'));
      }
    } catch (_) {
      if (mounted) {
        await _load();
        if (mounted) {
          setState(() => _actionError = context.tr('driver.error'));
        }
      }
    } finally {
      if (mounted) {
        setState(() => _busyAssignments.remove(assignment.id));
      }
    }
  }

  Future<void> _requestFailure(DriverAssignment assignment, String note) async {
    if (!_allows(assignment, 'failed') ||
        _busyAssignments.contains(assignment.id)) {
      return;
    }
    if (widget.previewContext != null &&
        !widget.previewContext!.mutationsAllowed) {
      setState(() {
        _actionError = context.tr('driver.preview.mutation_blocked');
      });
      return;
    }

    setState(() {
      _busyAssignments.add(assignment.id);
      _actionError = null;
    });

    try {
      await widget.onFailedDeliveryRequested(
        assignment,
        note: note.trim().isEmpty ? null : note.trim(),
      );
      await _load();
    } on DriverSessionExpiredException {
      widget.onSessionExpired?.call();
    } on DriverOfflineException {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.offline'));
      }
    } catch (_) {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.error'));
      }
    } finally {
      if (mounted) {
        setState(() => _busyAssignments.remove(assignment.id));
      }
    }
  }

  bool _requiresCollection(DriverAssignment assignment) =>
      (assignment.settlement?.amountToCollectNow ?? 0) > 0.0001;

  String _deliveryActionLabel(DriverAssignment assignment) => context.tr(
        _requiresCollection(assignment)
            ? 'driver.collection.collect_and_deliver'
            : 'driver.collection.deliver_no_collection',
      );

  Future<void> _completeDelivery(DriverAssignment assignment) async {
    if (!_requiresCollection(assignment)) {
      await _requestDelivered(assignment);
      return;
    }

    final repository = widget.repository;
    final settlement = assignment.settlement;
    if (repository is! DriverCollectionRepository || settlement == null) {
      setState(() {
        _actionError = context.tr('driver.collection.unavailable');
      });
      return;
    }
    final collectionRepository = repository as DriverCollectionRepository;

    var amountText = foodexMoneyAmount(
      settlement.amountToCollectNow,
      settlement.currency,
    );
    final precisionSample = foodexMoneyAmount(0, settlement.currency);
    final decimalIndex = precisionSample.indexOf('.');
    final fractionDigits =
        decimalIndex < 0 ? 0 : precisionSample.length - decimalIndex - 1;
    final amountPattern = RegExp(r'^\d+(?:\.\d+)?$');
    final amount = await showDialog<double>(
      context: context,
      builder: (dialogContext) {
        String? amountError;

        return StatefulBuilder(
          builder: (dialogContext, setDialogState) {
            void confirmAmount() {
              final raw = amountText.trim();
              final parsed = double.tryParse(raw);
              final fraction = raw.contains('.') ? raw.split('.').last : '';
              final valid = parsed != null &&
                  parsed > 0 &&
                  parsed <= settlement.amountToCollectNow + 0.0005 &&
                  amountPattern.hasMatch(raw) &&
                  fraction.length <= fractionDigits;

              if (!valid) {
                setDialogState(() {
                  amountError = dialogContext.tr(
                    'driver.collection.invalid_amount',
                  );
                });
                return;
              }

              Navigator.of(dialogContext).pop(parsed);
            }

            return AlertDialog(
              title: Text(
                dialogContext.tr('driver.collection.collect_and_deliver'),
              ),
              content: TextFormField(
                key: const Key('driver-collection-amount'),
                initialValue: amountText,
                autofocus: true,
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                textInputAction: TextInputAction.done,
                onChanged: (value) => amountText = value,
                onFieldSubmitted: (_) => confirmAmount(),
                decoration: InputDecoration(
                  labelText: dialogContext.tr('driver.collection.amount'),
                  suffixText: settlement.currency,
                  helperText:
                      '${dialogContext.tr('driver.settlement.collect_now')}: ${foodexMoneyText(settlement.amountToCollectNow, settlement.currency)}',
                  errorText: amountError,
                ),
              ),
              actions: [
                TextButton(
                  onPressed: () => Navigator.of(dialogContext).pop(),
                  child: Text(dialogContext.tr('driver.action.cancel')),
                ),
                FilledButton(
                  key: const Key('driver-collection-confirm'),
                  onPressed: confirmAmount,
                  child: Text(dialogContext.tr('driver.action.confirm')),
                ),
              ],
            );
          },
        );
      },
    );
    if (amount == null || !mounted) return;
    if (_busyAssignments.contains(assignment.id)) return;

    setState(() {
      _busyAssignments.add(assignment.id);
      _actionError = null;
    });

    try {
      final result = await collectionRepository.collect(
        assignment.id,
        amount: amount,
        idempotencyKey:
            'driver-collect-${assignment.id}-${(settlement.remainingAmount * 1000).round()}-${(amount * 1000).round()}',
      );
      final fresh = await _fetchAuthoritativeAssignment(assignment.id);
      if (!mounted || fresh == null) return;

      if (result.remainingAmount <= 0.0001) {
        await widget.onDeliveredRequested(fresh);
      } else {
        setState(() {
          _actionError =
              '${context.tr('driver.collection.remaining')}: ${foodexMoneyText(result.remainingAmount, result.currency)}';
        });
      }
      await _load();
    } on DriverSessionExpiredException {
      widget.onSessionExpired?.call();
    } on DriverOfflineException {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.offline'));
      }
    } catch (_) {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.error'));
      }
    } finally {
      if (mounted) {
        setState(() => _busyAssignments.remove(assignment.id));
      }
    }
  }

  Future<void> _requestDelivered(DriverAssignment assignment) async {
    if (!_allows(assignment, 'delivered') ||
        _busyAssignments.contains(assignment.id)) {
      return;
    }
    if (widget.previewContext != null &&
        !widget.previewContext!.mutationsAllowed) {
      setState(() {
        _actionError = context.tr('driver.preview.mutation_blocked');
      });
      return;
    }

    setState(() {
      _busyAssignments.add(assignment.id);
      _actionError = null;
    });

    try {
      await widget.onDeliveredRequested(assignment);
      // Completion sheets can be cancelled; display success only after a
      // fresh server confirmation, never from the button click alone.
      DriverAssignment? confirmed;
      try {
        confirmed = await _fetchAuthoritativeAssignment(assignment.id);
      } catch (_) {
        // A status-refresh failure must not undo a completed delivery.
      }
      if (mounted &&
          confirmed?.status == 'delivered' &&
          confirmed?.settlement?.remainderMethod == 'account_debt' &&
          (confirmed?.settlement?.remainingAmount ?? 0) > 0.0001) {
        final due = confirmed!.settlement!;
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            key: const Key('driver-credit-delivered-with-balance'),
            content: Text(
              (Localizations.localeOf(context).languageCode == 'ar'
                      ? 'تم التسليم — متبقي '
                      : 'Delivered — balance due ') +
                  foodexMoneyText(due.remainingAmount, due.currency),
            ),
          ),
        );
      }
      await _load();
    } on DriverSessionExpiredException {
      widget.onSessionExpired?.call();
    } on DriverOfflineException {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.offline'));
      }
    } catch (_) {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.error'));
      }
    } finally {
      if (mounted) {
        setState(() => _busyAssignments.remove(assignment.id));
      }
    }
  }

  Future<void> _showStartDeliverySheet(DriverAssignment assignment) async {
    if (!_allows(assignment, 'out_for_delivery') ||
        _busyAssignments.contains(assignment.id)) {
      return;
    }

    var note = '';
    final decision = await showModalBottomSheet<_StartDeliveryDecision>(
      context: context,
      showDragHandle: true,
      isScrollControlled: true,
      builder: (sheetContext) {
        return SafeArea(
          top: false,
          child: Padding(
            padding: EdgeInsets.fromLTRB(
              20,
              4,
              20,
              20 + MediaQuery.of(sheetContext).viewInsets.bottom,
            ),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  context.tr('driver.action.start_delivery'),
                  style: Theme.of(context)
                      .textTheme
                      .titleLarge
                      ?.copyWith(fontWeight: FontWeight.w800),
                ),
                const SizedBox(height: 6),
                Text(
                  assignment.reference,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                ),
                const SizedBox(height: 16),
                TextField(
                  key: const Key('driver-active-start-note'),
                  onChanged: (value) => note = value,
                  minLines: 2,
                  maxLines: 4,
                  decoration: InputDecoration(
                    labelText: context.tr('driver.action.note_optional'),
                    border: const OutlineInputBorder(),
                  ),
                ),
                const SizedBox(height: 16),
                Row(
                  children: [
                    if (_allows(assignment, 'failed')) ...[
                      Expanded(
                        child: OutlinedButton(
                          key: Key('driver-active-failed-${assignment.id}'),
                          onPressed: () => Navigator.of(sheetContext)
                              .pop(_StartDeliveryDecision.failed(note)),
                          child: Text(
                            context.tr('driver.action.delivery_failed'),
                          ),
                        ),
                      ),
                      const SizedBox(width: 12),
                    ],
                    Expanded(
                      child: FilledButton(
                        key: Key(
                          'driver-active-confirm-start-${assignment.id}',
                        ),
                        onPressed: () => Navigator.of(sheetContext)
                            .pop(_StartDeliveryDecision.start(note)),
                        child: Text(
                          context.tr('driver.action.confirm_start_delivery'),
                        ),
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
        );
      },
    );

    if (decision == null || !mounted) return;
    if (decision.failed) {
      await _requestFailure(assignment, decision.note);
      return;
    }

    final normalizedNote = decision.note.trim();
    await _transition(
      assignment,
      'out_for_delivery',
      note: normalizedNote.isEmpty ? null : normalizedNote,
    );
  }

  Future<DriverAssignment?> _fetchAuthoritativeAssignment(int id) async {
    try {
      final rows = await widget.repository.list(widget.channel);
      for (final row in rows) {
        if (row.id != id || row.channel != widget.channel) continue;
        final preview = widget.previewContext;
        if (preview != null &&
            !preview.allowsAssignment(
              assignmentChannel: row.channel,
              assignmentStoreId: row.storeId,
            )) {
          continue;
        }
        return row;
      }
      return null;
    } on DriverSessionExpiredException {
      widget.onSessionExpired?.call();
      return null;
    } on DriverOfflineException {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.offline'));
      }
      return null;
    } catch (_) {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.error'));
      }
      return null;
    }
  }

  Future<void> _runDetailAction(
    BuildContext sheetContext,
    DriverAssignment assignment,
    Future<void> Function() action,
  ) async {
    Navigator.of(sheetContext).pop();
    await action();
    if (!mounted) return;

    final fresh = await _fetchAuthoritativeAssignment(assignment.id);
    if (fresh != null && mounted) {
      await _showDetail(fresh);
    }
  }

  Widget _detailActions(
    BuildContext sheetContext,
    DriverAssignment assignment,
  ) {
    final busy = _busyAssignments.contains(assignment.id);
    final buttons = <Widget>[];

    if (assignment.status == 'assigned' && _allows(assignment, 'accepted')) {
      buttons.add(
        FilledButton(
          key: Key('driver-detail-accept-${assignment.id}'),
          onPressed: busy
              ? null
              : () => _runDetailAction(
                    sheetContext,
                    assignment,
                    () => _transition(assignment, 'accepted'),
                  ),
          child: Text(_statusLabel('accepted')),
        ),
      );
    }

    if (assignment.status == 'accepted' && _allows(assignment, 'picked_up')) {
      buttons.add(
        FilledButton.tonal(
          key: Key('driver-detail-pickup-${assignment.id}'),
          onPressed: busy
              ? null
              : () => _runDetailAction(
                    sheetContext,
                    assignment,
                    () => _receiveOrder(assignment),
                  ),
          child: Text(_statusLabel('picked_up')),
        ),
      );
    }

    if (const {'accepted', 'picked_up'}.contains(assignment.status) &&
        _allows(assignment, 'out_for_delivery')) {
      buttons.add(
        FilledButton(
          key: Key('driver-detail-start-${assignment.id}'),
          onPressed: busy
              ? null
              : () => _runDetailAction(
                    sheetContext,
                    assignment,
                    () => _showStartDeliverySheet(assignment),
                  ),
          child: Text(context.tr('driver.action.start_delivery')),
        ),
      );
    }

    if (assignment.status == 'out_for_delivery' &&
        _allows(assignment, 'delivered')) {
      buttons.add(
        FilledButton(
          key: Key('driver-detail-delivered-${assignment.id}'),
          onPressed: busy
              ? null
              : () => _runDetailAction(
                    sheetContext,
                    assignment,
                    () => _completeDelivery(assignment),
                  ),
          child: Text(_deliveryActionLabel(assignment)),
        ),
      );
    }

    if (_allows(assignment, 'failed')) {
      buttons.add(
        OutlinedButton(
          key: Key('driver-detail-failed-${assignment.id}'),
          onPressed: busy
              ? null
              : () => _runDetailAction(
                    sheetContext,
                    assignment,
                    () => _requestFailure(assignment, ''),
                  ),
          child: Text(context.tr('driver.action.delivery_failed')),
        ),
      );
    }

    if (buttons.isEmpty) {
      return Text(context.tr('driver.action.none'));
    }

    return Wrap(spacing: 8, runSpacing: 8, children: buttons);
  }

  Future<void> _shareInvoicePdf(DriverAssignment assignment) async {
    final repository = widget.repository;
    final invoice = assignment.invoice;
    if (invoice == null || repository is! DriverInvoiceDocumentRepository) {
      if (mounted) {
        setState(() {
          _actionError = context.tr('driver.invoice.download_unavailable');
        });
      }
      return;
    }
    final documentRepository = repository as DriverInvoiceDocumentRepository;
    if (_busyAssignments.contains(assignment.id)) return;

    setState(() {
      _busyAssignments.add(assignment.id);
      _actionError = null;
    });

    try {
      final locale =
          Localizations.localeOf(context).languageCode == 'ar' ? 'ar' : 'en';
      final bytes = await documentRepository.downloadInvoicePdf(
        assignment.id,
        locale: locale,
      );
      final name = '${invoice.number}.pdf';
      await SharePlus.instance.share(
        ShareParams(
          files: [
            XFile.fromData(
              Uint8List.fromList(bytes),
              mimeType: 'application/pdf',
              name: name,
            ),
          ],
          fileNameOverrides: [name],
          subject: invoice.number,
        ),
      );
    } on DriverSessionExpiredException {
      widget.onSessionExpired?.call();
    } on DriverOfflineException {
      if (mounted) {
        setState(() => _actionError = context.tr('driver.offline'));
      }
    } catch (_) {
      if (mounted) {
        setState(() {
          _actionError = context.tr('driver.invoice.download_failed');
        });
      }
    } finally {
      if (mounted) {
        setState(() => _busyAssignments.remove(assignment.id));
      }
    }
  }

  Future<void> _showDetail(DriverAssignment assignment) async {
    await showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      isScrollControlled: true,
      builder: (sheetContext) => SafeArea(
        child: FractionallySizedBox(
          heightFactor: .9,
          child: DriverActiveAssignmentDetail(
            assignment: assignment,
            actions: _detailActions(sheetContext, assignment),
            onNavigationRequested: assignment.hasNavigation
                ? () async {
                    Navigator.of(sheetContext).pop();
                    await widget.onNavigationRequested(assignment);
                  }
                : null,
            onInvoicePdfRequested: assignment.invoice != null &&
                    assignment.invoice!.downloadPath.trim().isNotEmpty &&
                    widget.previewContext == null
                ? () => _shareInvoicePdf(assignment)
                : null,
          ),
        ),
      ),
    );
  }

  String _statusLabel(String status) {
    final key = 'driver.status.$status';
    final translated = context.tr(key);
    return translated == key ? status : translated;
  }

  Widget _actions(DriverAssignment assignment) {
    final busy = _busyAssignments.contains(assignment.id);
    final canAccept =
        assignment.status == 'assigned' && _allows(assignment, 'accepted');
    final canStart =
        const {'accepted', 'picked_up'}.contains(assignment.status) &&
            _allows(assignment, 'out_for_delivery');
    final canDeliver = assignment.status == 'out_for_delivery' &&
        _allows(assignment, 'delivered');
    final canFail = _allows(assignment, 'failed');

    if (!canAccept && !canStart && !canDeliver && !canFail) {
      return const SizedBox.shrink();
    }

    return Align(
      alignment: AlignmentDirectional.centerEnd,
      child: PopupMenuButton<String>(
        key: Key('driver-active-actions-${assignment.id}'),
        enabled: !busy,
        tooltip: context.tr('driver.detail.actions'),
        icon: Icon(
          Icons.more_horiz_rounded,
          key: Key('driver-active-actions-icon-${assignment.id}'),
          color: FoodexBrand.green,
          size: 22,
        ),
        onSelected: (action) {
          switch (action) {
            case 'accepted':
              unawaited(_transition(assignment, 'accepted'));
              break;
            case 'start':
              unawaited(_showStartDeliverySheet(assignment));
              break;
            case 'delivered':
              unawaited(_completeDelivery(assignment));
              break;
            case 'failed':
              unawaited(_requestFailure(assignment, ''));
              break;
          }
        },
        itemBuilder: (context) => [
          if (canAccept)
            PopupMenuItem<String>(
              key: Key('driver-active-accept-${assignment.id}'),
              value: 'accepted',
              child: Text(_statusLabel('accepted')),
            ),
          if (canStart)
            PopupMenuItem<String>(
              key: Key('driver-active-start-${assignment.id}'),
              value: 'start',
              child: Text(context.tr('driver.action.start_delivery')),
            ),
          if (canDeliver)
            PopupMenuItem<String>(
              key: Key('driver-active-delivered-${assignment.id}'),
              value: 'delivered',
              child: Text(_deliveryActionLabel(assignment)),
            ),
          if (canFail)
            PopupMenuItem<String>(
              key: Key('driver-active-card-failed-${assignment.id}'),
              value: 'failed',
              child: Text(context.tr('driver.action.delivery_failed')),
            ),
        ],
      ),
    );
  }

  Widget _legacyFilterControls() {
    final locale = MaterialLocalizations.of(context);
    final range = _dateRange;
    final rangeLabel = range == null
        ? context.tr('driver.filter.date_range')
        : '${locale.formatShortDate(range.start)} — ${locale.formatShortDate(range.end)}';

    return Padding(
      padding: const EdgeInsets.fromLTRB(12, 8, 12, 2),
      child: SizedBox(
        key: const Key('driver-filter-single-row'),
        height: 48,
        child: SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              OutlinedButton.icon(
                key: const Key('driver-delivery-date-range'),
                onPressed: _pickDateRange,
                icon: const Icon(Icons.date_range_rounded),
                label: Text(
                  rangeLabel,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              const SizedBox(width: 8),
              ChoiceChip(
                key: const Key('driver-filter-today'),
                label: Text(context.tr('driver.filter.today')),
                selected: _period == _DriverDeliveryPeriod.today,
                onSelected: (_) => setState(() {
                  _period = _DriverDeliveryPeriod.today;
                }),
              ),
              const SizedBox(width: 8),
              ChoiceChip(
                key: const Key('driver-filter-all'),
                label: Text(context.tr('driver.filter.all')),
                selected: _period == _DriverDeliveryPeriod.all,
                onSelected: (_) => setState(() {
                  _period = _DriverDeliveryPeriod.all;
                }),
              ),
              if (_period == _DriverDeliveryPeriod.custom) ...[
                const SizedBox(width: 4),
                IconButton(
                  key: const Key('driver-filter-clear-date'),
                  tooltip: context.tr('driver.filter.clear_date'),
                  onPressed: () => setState(() {
                    _dateRange = null;
                    _period = widget.channel == DriverChannel.b2b
                        ? _DriverDeliveryPeriod.all
                        : _DriverDeliveryPeriod.today;
                  }),
                  icon: const Icon(Icons.close_rounded),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }

  Widget _legacyReadyBody() {
    final rows = _filteredAssignments();
    return Column(
      children: [
        _legacyFilterControls(),
        Expanded(
          child: RefreshIndicator(
            onRefresh: _load,
            child: rows.isEmpty
                ? ListView(
                    key: const Key('driver-filter-empty'),
                    physics: const AlwaysScrollableScrollPhysics(),
                    padding: const EdgeInsets.all(28),
                    children: [
                      const SizedBox(height: 80),
                      Center(
                        child: Text(
                          context.tr(
                            _assignments.isEmpty
                                ? 'driver.empty'
                                : 'driver.filter.period_empty',
                          ),
                        ),
                      ),
                    ],
                  )
                : ListView.separated(
                    key: widget.initialAssignmentStatus != null
                        ? const Key('driver-active-status-filter')
                        : const Key('driver-active-assignment-list'),
                    padding: const EdgeInsets.fromLTRB(12, 8, 12, 20),
                    itemCount: rows.length,
                    separatorBuilder: (_, __) => const SizedBox(height: 10),
                    itemBuilder: (context, index) {
                      final assignment = rows[index];
                      return Card(
                        key: Key('driver-active-assignment-${assignment.id}'),
                        clipBehavior: Clip.antiAlias,
                        child: InkWell(
                          onTap: () => _showDetail(assignment),
                          child: Padding(
                            padding: const EdgeInsets.all(12),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.stretch,
                              children: [
                                Row(
                                  children: [
                                    Expanded(
                                      child: Text(
                                        assignment.reference,
                                        key: Key(
                                          'driver-active-reference-${assignment.id}',
                                        ),
                                        maxLines: 1,
                                        overflow: TextOverflow.ellipsis,
                                        style: Theme.of(context)
                                            .textTheme
                                            .titleMedium
                                            ?.copyWith(
                                              fontWeight: FontWeight.w800,
                                            ),
                                      ),
                                    ),
                                    const SizedBox(width: 6),
                                    Chip(
                                      visualDensity: VisualDensity.compact,
                                      materialTapTargetSize:
                                          MaterialTapTargetSize.shrinkWrap,
                                      label: Text(
                                        _statusLabel(assignment.status),
                                      ),
                                    ),
                                    const SizedBox(width: 2),
                                    _actions(assignment),
                                  ],
                                ),
                                if (assignment.storeName.isNotEmpty) ...[
                                  const SizedBox(height: 6),
                                  Text(assignment.storeName),
                                ],
                                if (assignment.customerName.isNotEmpty) ...[
                                  const SizedBox(height: 4),
                                  Text(assignment.customerName),
                                ],
                                if (assignment.address.isNotEmpty) ...[
                                  const SizedBox(height: 4),
                                  Text(
                                    assignment.address,
                                    maxLines: 2,
                                    overflow: TextOverflow.ellipsis,
                                  ),
                                ],
                              ],
                            ),
                          ),
                        ),
                      );
                    },
                  ),
          ),
        ),
      ],
    );
  }

  /// Presentation colors only; delivery statuses and actions are unchanged.
  Widget _premiumStatusBadge(DriverAssignment assignment) {
    final status = assignment.status.toLowerCase();
    final tone = switch (status) {
      'accepted' => FoodexBrand.greenDark,
      'picked_up' || 'out_for_delivery' || 'in_transit' => FoodexBrand.blue,
      'failed' => FoodexBrand.orange,
      'delivered' || 'completed' => FoodexBrand.red,
      _ => FoodexBrand.muted,
    };
    final surface = switch (status) {
      'accepted' => FoodexBrand.greenSoft,
      'picked_up' ||
      'out_for_delivery' ||
      'in_transit' =>
        DriverUiPalette.infoSurface,
      'failed' => FoodexBrand.orangeSoft,
      'delivered' || 'completed' => DriverUiPalette.dangerSurface,
      _ => DriverUiPalette.neutralSurface,
    };
    return Chip(
      key: Key('driver-active-status-${assignment.id}'),
      visualDensity: VisualDensity.compact,
      materialTapTargetSize: MaterialTapTargetSize.shrinkWrap,
      padding: const EdgeInsets.symmetric(horizontal: 5),
      backgroundColor: surface,
      side: BorderSide(color: surface),
      shape: const StadiumBorder(),
      label: Text(
        _statusLabel(assignment.status),
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
        style: TextStyle(
          color: tone,
          fontSize: 12,
          fontWeight: FontWeight.w800,
        ),
      ),
    );
  }

  DateTime? _assignmentDate(DriverAssignment assignment) {
    for (final value in [assignment.assignedAt, assignment.createdAt]) {
      final parsed = DateTime.tryParse(value);
      if (parsed != null) return parsed.toLocal();
    }
    return null;
  }

  List<DriverAssignment> _filteredAssignments() {
    if (_period == _DriverDeliveryPeriod.all) return _assignments;
    final now = DateTime.now();
    final range = _period == _DriverDeliveryPeriod.today
        ? DateTimeRange(
            start: DateTime(now.year, now.month, now.day),
            end: DateTime(now.year, now.month, now.day, 23, 59, 59, 999),
          )
        : _dateRange;
    if (range == null) return _assignments;

    final start = DateTime(
      range.start.year,
      range.start.month,
      range.start.day,
    );
    final end = DateTime(
      range.end.year,
      range.end.month,
      range.end.day,
      23,
      59,
      59,
      999,
    );
    return _assignments.where((assignment) {
      final date = _assignmentDate(assignment);
      if (date == null) {
        return _period != _DriverDeliveryPeriod.custom;
      }
      return !date.isBefore(start) && !date.isAfter(end);
    }).toList(growable: false);
  }

  Future<void> _pickDateRange() async {
    final now = DateTime.now();
    final initial = _dateRange ??
        DateTimeRange(start: now.subtract(const Duration(days: 7)), end: now);
    final picked = await showDateRangePicker(
      context: context,
      firstDate: DateTime(now.year - 3),
      lastDate: DateTime(now.year + 1),
      initialDateRange: initial,
    );
    if (picked == null || !mounted) return;
    setState(() {
      _dateRange = picked;
      _period = _DriverDeliveryPeriod.custom;
    });
  }

  Widget _filterControls() {
    if (widget.channel != DriverChannel.b2b) return _legacyFilterControls();
    final locale = MaterialLocalizations.of(context);
    final range = _dateRange;
    final rangeLabel = range == null
        ? context.tr('driver.filter.date_range')
        : '${locale.formatShortDate(range.start)} — ${locale.formatShortDate(range.end)}';
    const inactiveBorder = DriverUiPalette.dividerGreen;
    const activeBorder = DriverUiPalette.greenBorderStrong;

    Widget periodChip({
      required Key key,
      required String label,
      required _DriverDeliveryPeriod period,
    }) {
      final selected = _period == period;
      return ChoiceChip(
        key: key,
        label: Text(label),
        selected: selected,
        showCheckmark: false,
        selectedColor: FoodexBrand.greenSoft,
        backgroundColor: FoodexBrand.surface,
        side: BorderSide(color: selected ? activeBorder : inactiveBorder),
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(13),
        ),
        labelStyle: TextStyle(
          color: selected ? FoodexBrand.greenDark : FoodexBrand.inkSoft,
          fontWeight: selected ? FontWeight.w800 : FontWeight.w600,
          fontSize: 12,
        ),
        onSelected: (_) => setState(() => _period = period),
      );
    }

    return Padding(
      padding: const EdgeInsetsDirectional.fromSTEB(12, 10, 12, 4),
      child: Container(
        decoration: BoxDecoration(
          color: FoodexBrand.surface,
          borderRadius: BorderRadius.circular(20),
          border: Border.all(color: inactiveBorder),
          boxShadow: const [
            BoxShadow(
              color: DriverUiPalette.cardShadow,
              blurRadius: 15,
              offset: Offset(0, 4),
            ),
          ],
        ),
        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
        child: SizedBox(
          key: const Key('driver-filter-single-row'),
          height: 48,
          child: SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                periodChip(
                  key: const Key('driver-filter-all'),
                  label: context.tr('driver.filter.all'),
                  period: _DriverDeliveryPeriod.all,
                ),
                const SizedBox(width: 6),
                periodChip(
                  key: const Key('driver-filter-today'),
                  label: context.tr('driver.filter.today'),
                  period: _DriverDeliveryPeriod.today,
                ),
                const SizedBox(width: 6),
                OutlinedButton.icon(
                  key: const Key('driver-delivery-date-range'),
                  onPressed: _pickDateRange,
                  icon: const Icon(Icons.date_range_rounded, size: 17),
                  label: Text(
                    rangeLabel,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      fontSize: 12,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                  style: OutlinedButton.styleFrom(
                    foregroundColor: _period == _DriverDeliveryPeriod.custom
                        ? FoodexBrand.greenDark
                        : FoodexBrand.inkSoft,
                    backgroundColor: _period == _DriverDeliveryPeriod.custom
                        ? FoodexBrand.greenSoft
                        : FoodexBrand.surface,
                    side: BorderSide(
                      color: _period == _DriverDeliveryPeriod.custom
                          ? activeBorder
                          : inactiveBorder,
                    ),
                    minimumSize: const Size(0, 38),
                    padding: const EdgeInsets.symmetric(horizontal: 10),
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(13),
                    ),
                  ),
                ),
                if (_period == _DriverDeliveryPeriod.custom) ...[
                  const SizedBox(width: 2),
                  IconButton(
                    key: const Key('driver-filter-clear-date'),
                    tooltip: context.tr('driver.filter.clear_date'),
                    onPressed: () => setState(() {
                      _dateRange = null;
                      _period = widget.channel == DriverChannel.b2b
                          ? _DriverDeliveryPeriod.all
                          : _DriverDeliveryPeriod.today;
                    }),
                    icon: const Icon(Icons.close_rounded, size: 19),
                  ),
                ],
              ],
            ),
          ),
        ),
      ),
    );
  }

  Widget _readyBody() {
    if (widget.channel != DriverChannel.b2b) return _legacyReadyBody();
    final rows = _filteredAssignments();
    return ColoredBox(
      color: DriverUiPalette.mintSurface,
      child: Column(
        children: [
          _filterControls(),
          Expanded(
            child: RefreshIndicator(
              onRefresh: _load,
              child: rows.isEmpty
                  ? ListView(
                      key: const Key('driver-filter-empty'),
                      physics: const AlwaysScrollableScrollPhysics(),
                      padding: const EdgeInsets.all(28),
                      children: [
                        const SizedBox(height: 80),
                        Center(
                          child: Text(
                            context.tr(
                              _assignments.isEmpty
                                  ? 'driver.empty'
                                  : 'driver.filter.period_empty',
                            ),
                          ),
                        ),
                      ],
                    )
                  : ListView.separated(
                      key: widget.initialAssignmentStatus != null
                          ? const Key('driver-active-status-filter')
                          : const Key('driver-active-assignment-list'),
                      padding: const EdgeInsetsDirectional.fromSTEB(
                        12,
                        10,
                        12,
                        24,
                      ),
                      itemCount: rows.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 10),
                      itemBuilder: (context, index) {
                        final assignment = rows[index];
                        return Card(
                          key: Key('driver-active-assignment-${assignment.id}'),
                          margin: EdgeInsets.zero,
                          color: FoodexBrand.surface,
                          elevation: 3,
                          shadowColor: DriverUiPalette.raisedShadow,
                          shape: RoundedRectangleBorder(
                            borderRadius: BorderRadius.circular(22),
                            side: const BorderSide(
                              color: DriverUiPalette.softBorder,
                            ),
                          ),
                          clipBehavior: Clip.antiAlias,
                          child: InkWell(
                            onTap: () => _showDetail(assignment),
                            child: Padding(
                              padding: const EdgeInsets.fromLTRB(
                                14,
                                12,
                                14,
                                10,
                              ),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.stretch,
                                children: [
                                  Row(
                                    children: [
                                      Expanded(
                                        child: Text(
                                          assignment.reference,
                                          key: Key(
                                            'driver-active-reference-${assignment.id}',
                                          ),
                                          maxLines: 1,
                                          overflow: TextOverflow.ellipsis,
                                          style: Theme.of(context)
                                              .textTheme
                                              .titleMedium
                                              ?.copyWith(
                                                color: FoodexBrand.ink,
                                                fontWeight: FontWeight.w900,
                                              ),
                                        ),
                                      ),
                                      const SizedBox(width: 6),
                                      _premiumStatusBadge(assignment),
                                      const SizedBox(width: 2),
                                      _actions(assignment),
                                    ],
                                  ),
                                  if (assignment.storeName.isNotEmpty) ...[
                                    const SizedBox(height: 10),
                                    Row(
                                      children: [
                                        const Icon(
                                          Icons.storefront_outlined,
                                          size: 19,
                                          color: FoodexBrand.greenDark,
                                        ),
                                        const SizedBox(width: 8),
                                        Expanded(
                                          child: Text(
                                            assignment.storeName,
                                            style: const TextStyle(
                                              color: FoodexBrand.ink,
                                              fontWeight: FontWeight.w800,
                                              fontSize: 14,
                                            ),
                                          ),
                                        ),
                                      ],
                                    ),
                                  ],
                                  if (assignment.customerName.isNotEmpty) ...[
                                    const SizedBox(height: 5),
                                    Padding(
                                      padding: const EdgeInsetsDirectional.only(
                                        start: 27,
                                      ),
                                      child: Text(
                                        assignment.customerName,
                                        style: const TextStyle(
                                          color: FoodexBrand.muted,
                                          fontSize: 12,
                                          fontWeight: FontWeight.w600,
                                        ),
                                      ),
                                    ),
                                  ],
                                  if (assignment.address.isNotEmpty) ...[
                                    const SizedBox(height: 10),
                                    Container(
                                      key: Key(
                                        'driver-active-address-${assignment.id}',
                                      ),
                                      width: double.infinity,
                                      padding: const EdgeInsets.all(11),
                                      decoration: BoxDecoration(
                                        color: DriverUiPalette.neutralFill,
                                        borderRadius: BorderRadius.circular(15),
                                        border: Border.all(
                                          color: DriverUiPalette.neutralBorder,
                                        ),
                                      ),
                                      child: Row(
                                        crossAxisAlignment:
                                            CrossAxisAlignment.start,
                                        children: [
                                          const Icon(
                                            Icons.location_on_outlined,
                                            size: 19,
                                            color: FoodexBrand.green,
                                          ),
                                          const SizedBox(width: 8),
                                          Expanded(
                                            child: Column(
                                              crossAxisAlignment:
                                                  CrossAxisAlignment.start,
                                              children: [
                                                Text(
                                                  context.tr(
                                                    'driver.detail.address',
                                                  ),
                                                  style: const TextStyle(
                                                    fontSize: 11,
                                                    color: FoodexBrand.muted,
                                                    fontWeight: FontWeight.w800,
                                                  ),
                                                ),
                                                const SizedBox(height: 3),
                                                Text(
                                                  assignment.address,
                                                  softWrap: true,
                                                  style: const TextStyle(
                                                    fontSize: 12,
                                                    color: FoodexBrand.inkSoft,
                                                    height: 1.5,
                                                  ),
                                                ),
                                              ],
                                            ),
                                          ),
                                        ],
                                      ),
                                    ),
                                  ],
                                  const SizedBox(height: 4),
                                  Align(
                                    alignment: AlignmentDirectional.centerEnd,
                                    child: TextButton.icon(
                                      key: Key(
                                        'driver-active-details-${assignment.id}',
                                      ),
                                      onPressed: () => _showDetail(assignment),
                                      icon: const Icon(
                                        Icons.arrow_forward_rounded,
                                        size: 17,
                                      ),
                                      label: Text(
                                        context.tr('driver.detail.title'),
                                      ),
                                      style: TextButton.styleFrom(
                                        foregroundColor: FoodexBrand.greenDark,
                                        textStyle: const TextStyle(
                                          fontSize: 12,
                                          fontWeight: FontWeight.w800,
                                        ),
                                      ),
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                        );
                      },
                    ),
            ),
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final body = switch (_state) {
      _DriverActiveLoadState.loading => const Center(
          child: CircularProgressIndicator(),
        ),
      _DriverActiveLoadState.empty => _readyBody(),
      _DriverActiveLoadState.error => _RetryState(
          message: context.tr('driver.error'),
          onRetry: _load,
        ),
      _DriverActiveLoadState.offline => _RetryState(
          message: context.tr('driver.offline'),
          onRetry: _load,
        ),
      _DriverActiveLoadState.ready => _readyBody(),
    };

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (_actionError != null)
          MaterialBanner(
            key: const Key('driver-action-error'),
            content: Text(_actionError!),
            actions: [
              TextButton(
                onPressed: () => setState(() => _actionError = null),
                child: const Icon(Icons.close),
              ),
            ],
          ),
        if (_staleErrorKey != null && _assignments.isNotEmpty)
          _DriverStaleDataBanner(
            errorKey: _staleErrorKey!,
            lastSuccessfulAt: _lastSuccessfulAt,
          ),
        Expanded(child: body),
      ],
    );
  }
}

class _DriverStaleDataBanner extends StatelessWidget {
  const _DriverStaleDataBanner({
    required this.errorKey,
    required this.lastSuccessfulAt,
  });

  final String errorKey;
  final DateTime? lastSuccessfulAt;

  @override
  Widget build(BuildContext context) {
    final lastSuccessfulAt = this.lastSuccessfulAt;
    final time = lastSuccessfulAt == null
        ? null
        : '${lastSuccessfulAt.hour.toString().padLeft(2, '0')}:'
            '${lastSuccessfulAt.minute.toString().padLeft(2, '0')}';

    return Container(
      key: const Key('driver-active-stale'),
      margin: const EdgeInsets.fromLTRB(12, 6, 12, 0),
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 9),
      decoration: BoxDecoration(
        color: DriverUiPalette.warningSurface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: DriverUiPalette.warningBorder),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(
            Icons.cloud_off_outlined,
            size: 18,
            color: DriverUiPalette.warningInk,
          ),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              [
                context.tr('driver.data.stale'),
                context.tr(errorKey),
                if (time != null)
                  '${context.tr('driver.data.last_confirmed_update')}: $time',
              ].join(' · '),
              maxLines: 3,
              overflow: TextOverflow.ellipsis,
              style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: DriverUiPalette.warningDeepInk,
                    fontWeight: FontWeight.w700,
                  ),
            ),
          ),
        ],
      ),
    );
  }
}

class DriverActiveAssignmentDetail extends StatelessWidget {
  const DriverActiveAssignmentDetail({
    super.key,
    required this.assignment,
    this.actions,
    this.onNavigationRequested,
    this.onInvoicePdfRequested,
  });

  final DriverAssignment assignment;
  final Widget? actions;
  final Future<void> Function()? onNavigationRequested;
  final Future<void> Function()? onInvoicePdfRequested;

  String _value(BuildContext context, String value) {
    if (value.trim().isNotEmpty) return value;
    return context.tr('driver.detail.unknown');
  }

  @override
  Widget build(BuildContext context) {
    final payment = [
      assignment.paymentMethod,
      assignment.paymentStatus,
    ].where((value) => value.trim().isNotEmpty).join(' · ');
    final statusKey = 'driver.status.${assignment.status}';
    final translatedStatus = context.tr(statusKey);
    final statusLabel =
        translatedStatus == statusKey ? assignment.status : translatedStatus;
    final orderStatusKey = 'driver.order_status.${assignment.orderStatus}';
    final translatedOrderStatus = context.tr(orderStatusKey);
    final orderStatusLabel = assignment.orderStatus.trim().isEmpty
        ? context.tr('driver.detail.unknown')
        : translatedOrderStatus == orderStatusKey
            ? assignment.orderStatus
            : translatedOrderStatus;
    final settlement = assignment.settlement;
    String settlementLabel(String namespace, String value) {
      if (value.trim().isEmpty) return context.tr('driver.detail.unknown');
      final key = '$namespace.${value.toLowerCase()}';
      final translated = context.tr(key);
      return translated == key ? value : translated;
    }

    String money(double amount, String currency) =>
        foodexMoneyText(amount, currency);

    return ListView(
      key: Key('driver-active-detail-${assignment.id}'),
      padding: const EdgeInsets.fromLTRB(12, 6, 12, 20),
      children: [
        Text(
          context.tr('driver.detail.title'),
          style: Theme.of(context)
              .textTheme
              .titleLarge
              ?.copyWith(fontWeight: FontWeight.w800),
        ),
        const SizedBox(height: 18),
        _DetailRow(
          label: context.tr('driver.detail.order'),
          value: assignment.reference,
        ),
        _DetailRow(
          label: context.tr('driver.detail.status'),
          value: statusLabel,
        ),
        if (assignment.orderStatus.trim().isNotEmpty)
          _DetailRow(
            label: context.tr('driver.detail.order_status'),
            value: orderStatusLabel,
          ),
        _DetailRow(
          label: context.tr('driver.detail.store'),
          value: _value(context, assignment.storeName),
        ),
        _DetailRow(
          label: context.tr('driver.detail.customer'),
          value: _value(context, assignment.customerName),
        ),
        _DetailRow(
          label: context.tr('driver.detail.phone'),
          value: _value(context, assignment.customerPhone),
        ),
        const SizedBox(height: 8),
        Container(
          key: Key('driver-detail-address-card-${assignment.id}'),
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            color: DriverUiPalette.successSurface,
            borderRadius: BorderRadius.circular(16),
            border: Border.all(color: DriverUiPalette.successBorder),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Icon(
                    Icons.location_on_outlined,
                    color: DriverUiPalette.successInk,
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          context.tr('driver.detail.address'),
                          style: Theme.of(context)
                              .textTheme
                              .labelLarge
                              ?.copyWith(fontWeight: FontWeight.w800),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          _value(context, assignment.address),
                          key: Key('driver-detail-address-${assignment.id}'),
                          style: Theme.of(context).textTheme.bodyMedium,
                        ),
                      ],
                    ),
                  ),
                ],
              ),
              if (onNavigationRequested != null) ...[
                const SizedBox(height: 10),
                FilledButton.icon(
                  key: Key('driver-active-navigate-${assignment.id}'),
                  onPressed: onNavigationRequested,
                  icon: const Icon(Icons.map_outlined),
                  label: Text(context.tr('driver.navigation.open')),
                ),
              ],
            ],
          ),
        ),
        if (actions != null) ...[
          const SizedBox(height: 14),
          Text(
            context.tr('driver.detail.actions'),
            style: Theme.of(context)
                .textTheme
                .titleMedium
                ?.copyWith(fontWeight: FontWeight.w800),
          ),
          const SizedBox(height: 10),
          actions!,
        ],
        if (assignment.invoice != null) ...[
          const SizedBox(height: 12),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              OutlinedButton.icon(
                key: Key('driver-active-open-invoice-${assignment.id}'),
                onPressed: () => _showInvoice(context, assignment.invoice!),
                icon: const Icon(Icons.receipt_long_rounded),
                label: Text(
                  '${context.tr('driver.invoice.open')} · ${assignment.invoice!.number}',
                ),
              ),
              if (onInvoicePdfRequested != null)
                FilledButton.tonalIcon(
                  key: Key('driver-active-download-invoice-${assignment.id}'),
                  onPressed: onInvoicePdfRequested,
                  icon: const Icon(Icons.picture_as_pdf_outlined),
                  label: Text(context.tr('driver.invoice.download')),
                ),
            ],
          ),
        ],
        if (settlement != null) ...[
          const SizedBox(height: 14),
          Card(
            key: Key('driver-settlement-${assignment.id}'),
            child: Padding(
              padding: const EdgeInsets.all(14),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    context.tr('driver.settlement.title'),
                    style: Theme.of(context)
                        .textTheme
                        .titleMedium
                        ?.copyWith(fontWeight: FontWeight.w800),
                  ),
                  const SizedBox(height: 8),
                  _DetailRow(
                    label: context.tr('driver.settlement.order_total'),
                    value: money(settlement.orderTotal, settlement.currency),
                  ),
                  _DetailRow(
                    label: context.tr('driver.settlement.balance_applied'),
                    value: money(
                      settlement.balanceApplied,
                      settlement.currency,
                    ),
                  ),
                  _DetailRow(
                    label: context.tr('driver.settlement.remaining'),
                    value: money(
                      settlement.remainingAmount,
                      settlement.currency,
                    ),
                  ),
                  _DetailRow(
                    label: context.tr('driver.settlement.remainder_method'),
                    value: settlementLabel(
                      'driver.settlement.remainder',
                      settlement.remainderMethod,
                    ),
                  ),
                  _DetailRow(
                    label: context.tr('driver.settlement.payment_state'),
                    value: settlementLabel(
                      'driver.settlement.state',
                      settlement.paymentState,
                    ),
                  ),
                  _DetailRow(
                    label: context.tr('driver.settlement.collect_now'),
                    value: settlement.amountToCollectNow <= 0.0001
                        ? context.tr('driver.settlement.no_collection')
                        : money(
                            settlement.amountToCollectNow,
                            settlement.currency,
                          ),
                  ),
                  _DetailRow(
                    label: context.tr('driver.settlement.invoice_outstanding'),
                    value: money(
                      settlement.invoiceOutstandingAmount,
                      settlement.currency,
                    ),
                  ),
                ],
              ),
            ),
          ),
        ],
        const SizedBox(height: 10),
        _DetailRow(
          label: context.tr('driver.detail.payment'),
          value: _value(context, payment),
        ),
        _DetailRow(
          label: context.tr('driver.detail.total'),
          value: foodexMoneyText(
            assignment.grandTotal,
            assignment.currency,
            currencyFirst: true,
          ),
        ),
        _DetailRow(
          label: context.tr('driver.detail.note'),
          value: _value(context, assignment.customerNote),
        ),
        const SizedBox(height: 12),
        Text(
          context.tr('driver.detail.items'),
          style: Theme.of(context)
              .textTheme
              .titleMedium
              ?.copyWith(fontWeight: FontWeight.w800),
        ),
        const SizedBox(height: 8),
        if (assignment.items.isEmpty)
          Text(context.tr('driver.detail.no_items'))
        else
          ...assignment.items.asMap().entries.map((entry) {
            final index = entry.key;
            final item = entry.value;
            final quantity = item.quantity.toStringAsFixed(
              item.quantity == item.quantity.roundToDouble() ? 0 : 2,
            );
            final image = item.imageUrl.trim();

            return Card(
              key: Key('driver-detail-item-${assignment.id}-$index'),
              margin: const EdgeInsets.only(bottom: 10),
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    ClipRRect(
                      borderRadius: BorderRadius.circular(12),
                      child: SizedBox(
                        key: Key(
                          'driver-detail-item-image-${assignment.id}-$index',
                        ),
                        width: 64,
                        height: 64,
                        child: image.isEmpty
                            ? const ColoredBox(
                                color: DriverUiPalette.mutedSurface,
                                child: Icon(Icons.inventory_2_outlined),
                              )
                            : Image.network(
                                image,
                                fit: BoxFit.cover,
                                errorBuilder: (_, __, ___) => const ColoredBox(
                                  color: DriverUiPalette.mutedSurface,
                                  child: Icon(Icons.broken_image_outlined),
                                ),
                              ),
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            item.name,
                            style: Theme.of(context)
                                .textTheme
                                .titleSmall
                                ?.copyWith(fontWeight: FontWeight.w800),
                          ),
                          if (item.sku.trim().isNotEmpty) ...[
                            const SizedBox(height: 2),
                            Text(
                              item.sku,
                              style: Theme.of(context).textTheme.bodySmall,
                            ),
                          ],
                          const SizedBox(height: 6),
                          Text(
                            '${context.tr('driver.detail.item_variant')}: '
                            '${_value(context, item.variant)}',
                          ),
                          Text(
                            '${context.tr('driver.detail.item_quantity')}: '
                            '$quantity',
                          ),
                          Text(
                            '${context.tr('driver.detail.item_unit')}: '
                            '${_value(context, item.unit)}',
                          ),
                          if (item.packSize > 0)
                            Text(
                              '${context.tr('driver.detail.item_pack')}: '
                              '${item.packSize.toStringAsFixed(3)}',
                            ),
                          if (item.caseSize > 0)
                            Text(
                              '${context.tr('driver.detail.item_case')}: '
                              '${item.caseSize.toStringAsFixed(3)}',
                            ),
                          if ((item.quantityConversionFactor - 1).abs() >
                              0.0001) ...[
                            Text(
                              '${context.tr('driver.detail.item_conversion')}: '
                              '${item.quantityConversionFactor.toStringAsFixed(3)}',
                            ),
                            Text(
                              '${context.tr('driver.detail.base_bags')}: '
                              '${foodexQuantity(item.baseQuantity > 0
                                  ? item.baseQuantity
                                  : item.quantity *
                                      item.quantityConversionFactor)}',
                            ),
                          ],
                          Text(
                            '${context.tr('driver.detail.item_note')}: '
                            '${_value(context, item.note)}',
                          ),
                          if (item.lineTotal > 0) ...[
                            const SizedBox(height: 4),
                            Text(
                              '${context.tr('driver.detail.item_total')}: ${foodexMoneyText(item.lineTotal, assignment.currency)}',
                              style: const TextStyle(
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                          ],
                        ],
                      ),
                    ),
                  ],
                ),
              ),
            );
          }),
      ],
    );
  }
}

Future<void> _showInvoice(BuildContext context, DriverInvoice invoice) async {
  String label(String namespace, String value) {
    if (value.trim().isEmpty) return context.tr('driver.detail.unknown');
    final key = '$namespace.${value.toLowerCase()}';
    final translated = context.tr(key);
    return translated == key ? value : translated;
  }

  await showDialog<void>(
    context: context,
    builder: (dialogContext) => AlertDialog(
      title: Text('${context.tr('driver.invoice.title')} ${invoice.number}'),
      content: SizedBox(
        width: 520,
        child: SingleChildScrollView(
          key: Key('driver-active-invoice-detail-${invoice.id}'),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              _DetailRow(
                label: context.tr('driver.invoice.status'),
                value: label('driver.invoice_status', invoice.status),
              ),
              _DetailRow(
                label: context.tr('driver.invoice.revision'),
                value: invoice.revision.toString(),
              ),
              if (invoice.issuedAt.isNotEmpty)
                _DetailRow(
                  label: context.tr('driver.invoice.issued_at'),
                  value: invoice.issuedAt,
                ),
              const Divider(height: 24),
              ...invoice.items.map(
                (item) => Padding(
                  padding: const EdgeInsets.symmetric(vertical: 4),
                  child: Row(
                    children: [
                      Expanded(
                        child: Text(
                          item.sku.isEmpty
                              ? item.name
                              : '${item.sku} · ${item.name}',
                        ),
                      ),
                      Text(
                        '${foodexQuantity(item.quantity)} · ${foodexMoneyText(item.lineTotal, invoice.currency)}',
                      ),
                    ],
                  ),
                ),
              ),
              const Divider(height: 24),
              _DetailRow(
                label: context.tr('driver.invoice.subtotal'),
                value: foodexMoneyText(invoice.subtotal, invoice.currency),
              ),
              _DetailRow(
                label: context.tr('driver.invoice.discount'),
                value: foodexMoneyText(invoice.discountTotal, invoice.currency),
              ),
              _DetailRow(
                label: context.tr('driver.invoice.delivery'),
                value: foodexMoneyText(invoice.deliveryTotal, invoice.currency),
              ),
              _DetailRow(
                label: context.tr('driver.invoice.tax'),
                value: foodexMoneyText(invoice.taxTotal, invoice.currency),
              ),
              _DetailRow(
                label: context.tr('driver.invoice.total'),
                value: foodexMoneyText(invoice.grandTotal, invoice.currency),
              ),
              _DetailRow(
                label: context.tr('driver.invoice.payment'),
                value:
                    '${label('driver.payment_method', invoice.paymentMethod)} · '
                    '${label('driver.payment_status', invoice.paymentStatus)}',
              ),
            ],
          ),
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.of(dialogContext).pop(),
          child: Text(context.tr('driver.dismiss')),
        ),
      ],
    ),
  );
}

class _DetailRow extends StatelessWidget {
  const _DetailRow({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 10),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            SizedBox(
              width: 110,
              child: Text(label, style: Theme.of(context).textTheme.bodySmall),
            ),
            const SizedBox(width: 8),
            Expanded(child: Text(value)),
          ],
        ),
      );
}

class _StartDeliveryDecision {
  const _StartDeliveryDecision._({required this.failed, required this.note});

  factory _StartDeliveryDecision.start(String note) =>
      _StartDeliveryDecision._(failed: false, note: note);

  factory _StartDeliveryDecision.failed(String note) =>
      _StartDeliveryDecision._(failed: true, note: note);

  final bool failed;
  final String note;
}

class _RetryState extends StatelessWidget {
  const _RetryState({required this.message, required this.onRetry});

  final String message;
  final Future<void> Function() onRetry;

  @override
  Widget build(BuildContext context) => Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(message, textAlign: TextAlign.center),
              const SizedBox(height: 12),
              FilledButton.tonal(
                onPressed: onRetry,
                child: Text(context.tr('driver.retry')),
              ),
            ],
          ),
        ),
      );
}
