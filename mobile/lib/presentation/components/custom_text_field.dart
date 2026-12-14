import 'package:flutter/material.dart';

class CustomTextField extends StatelessWidget {
  final String? hint;
  final String? label;
  final IconData? icon;
  final Widget? suffixIcon;
  final TextEditingController? controller;
  final ValueChanged<String>? onChanged;
  final ValueChanged<String>? onFieldSubmitted;
  final FormFieldValidator<String>? validator;
  final bool obscureText;
  final bool enabled;
  final bool autocorrect;
  final bool enableSuggestions;
  final TextInputType keyboardType;
  final TextInputAction textInputAction;

  const CustomTextField({
    super.key,
    this.hint,
    this.label,
    this.icon,
    this.suffixIcon,
    this.controller,
    this.onChanged,
    this.onFieldSubmitted,
    this.validator,
    this.obscureText = false,
    this.enabled = true,
    this.autocorrect = false,
    this.enableSuggestions = true,
    this.keyboardType = TextInputType.text,
    this.textInputAction = TextInputAction.next,
  });

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;

    UnderlineInputBorder border(Color color) {
      return UnderlineInputBorder(
        borderRadius: BorderRadius.zero,
        borderSide: BorderSide(
          color: color,
          width: 1,
        ),
      );
    }

    return TextFormField(
      controller: controller,
      enabled: enabled,
      obscureText: obscureText,
      autocorrect: autocorrect,
      enableSuggestions: enableSuggestions,
      keyboardType: keyboardType,
      textInputAction: textInputAction,
      onChanged: onChanged,
      onFieldSubmitted: onFieldSubmitted,
      validator: validator,
      cursorColor: colors.primary,
      style: TextStyle(color: colors.primary,fontSize: 12),
      decoration: InputDecoration(
        labelText: label,
        hintText: hint,
        filled: false,
        hintStyle: TextStyle(
          color: colors.onSurfaceVariant,
          fontSize: 10,
        ),
        prefixIcon: icon != null
            ? Icon(icon, size: 15)
            : null,
        suffixIcon: suffixIcon,
        contentPadding: const EdgeInsets.symmetric(
          horizontal: 0,
          vertical: 14,
        ),
        border: border(colors.outlineVariant),
        enabledBorder: border(colors.outlineVariant),
        focusedBorder: border(colors.primary),
        disabledBorder: border(colors.outlineVariant),
        errorBorder: border(colors.error),
        focusedErrorBorder: border(colors.error),
      ),
    );
  }
}