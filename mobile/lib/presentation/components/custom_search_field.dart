import 'dart:async';
import 'package:flutter/material.dart';

class CustomSearchField extends StatefulWidget {
  final String hint;
  final ValueChanged<String>? onChanged;
  final ValueChanged<String>? onSubmitted;
  final Duration debounceDuration;
  final bool enabled;

  const CustomSearchField({
    super.key,
    this.hint = 'Search...',
    this.onChanged,
    this.onSubmitted,
    this.debounceDuration = const Duration(milliseconds: 300),
    this.enabled = true,
  });

  @override
  State<CustomSearchField> createState() =>
      _CustomSearchFieldState();
}

class _CustomSearchFieldState
    extends State<CustomSearchField> {
  final _controller = TextEditingController();
  Timer? _debounce;

  void _onChanged(String value) {
    setState(() {});

    _debounce?.cancel();
    _debounce = Timer(widget.debounceDuration, () {
      widget.onChanged?.call(value.trim());
    });
  }

  void _clear() {
    _debounce?.cancel();
    _controller.clear();

    setState(() {});
    widget.onChanged?.call('');
  }

  void _submit(String value) {
    _debounce?.cancel();
    widget.onChanged?.call(value.trim());
    widget.onSubmitted?.call(value.trim());
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;

    OutlineInputBorder border(Color color, [double width = 1]) {
      return OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: BorderSide(
          color: color,
          width: width,
        ),
      );
    }

    return TextField(
      controller: _controller,
      enabled: widget.enabled,
      onChanged: _onChanged,
      onSubmitted: _submit,
      textInputAction: TextInputAction.search,
      cursorColor: colors.primary,
      style: theme.textTheme.bodyMedium,
      decoration: InputDecoration(
        hintText: widget.hint,
        hintStyle: TextStyle(
          color: colors.onSurfaceVariant,
          fontSize: 14,
        ),
        prefixIcon: Icon(
          Icons.search_rounded,
          size: 22,
          color: colors.onSurfaceVariant,
        ),
        suffixIcon: _controller.text.isNotEmpty
            ? IconButton(
          tooltip: 'Clear search',
          onPressed: widget.enabled ? _clear : null,
          icon: const Icon(
            Icons.close_rounded,
            size: 18,
          ),
        )
            : null,
        filled: true,
        fillColor: colors.surfaceContainerLowest,
        isDense: true,
        contentPadding: const EdgeInsets.symmetric(
          horizontal: 16,
          vertical: 14,
        ),
        border: border(colors.outlineVariant),
        enabledBorder: border(colors.outlineVariant),
        focusedBorder: border(colors.primary, 1.5),
        disabledBorder: border(colors.outlineVariant),
      ),
    );
  }
}