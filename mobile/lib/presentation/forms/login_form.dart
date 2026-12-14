import 'package:flutter/material.dart';
import 'package:ppms_mobile/presentation/components/custom_button.dart';
import 'package:ppms_mobile/presentation/components/custom_text.dart';
import 'package:ppms_mobile/presentation/components/custom_text_field.dart';

class LoginForm extends StatelessWidget {
  const LoginForm({
    super.key,
    required this.formKey,
    required this.serverController,
    required this.emailController,
    required this.passwordController,
    required this.validateServer,
    required this.onSubmit,
    required this.onTogglePassword,
    this.isBusy = false,
    this.showPassword = false,
    this.error,
  });

  final GlobalKey<FormState> formKey;

  final TextEditingController serverController;
  final TextEditingController emailController;
  final TextEditingController passwordController;

  final String? Function(String?) validateServer;
  final VoidCallback onSubmit;
  final VoidCallback onTogglePassword;

  final bool isBusy;
  final bool showPassword;
  final String? error;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;

    return Form(
      key: formKey,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          // Header
          Column(
            children: [
              Container(
                padding: const EdgeInsets.all(14),
                decoration: BoxDecoration(
                  color: colors.primary,
                  borderRadius: BorderRadius.circular(14),
                ),
                child: Icon(
                  Icons.pages,
                  color: colors.onPrimary,
                  size: 26,
                ),
              ),

              const SizedBox(height: 30),

              CustomText(
                text: 'Welcome Back',
                color: colors.primary,
                fontSize: 24,
                fontWeight: FontWeight.w600,
              ),

              const SizedBox(height: 8),

              CustomText(
                text: 'Sign in to continue',
                color: colors.onSurfaceVariant,
                fontSize: 14,
              ),
            ],
          ),

          const SizedBox(height: 60),

          // Server URL
          CustomTextField(
            controller: serverController,
            label: 'Server URL',
            hint: 'https://your-ppms-server',
            icon: Icons.dns_outlined,
            enabled: !isBusy,
            keyboardType: TextInputType.url,
            textInputAction: TextInputAction.next,
            validator: validateServer,
          ),

          const SizedBox(height: 16),

          // Email
          CustomTextField(
            controller: emailController,
            label: 'Email',
            hint: 'Enter your email',
            icon: Icons.email_outlined,
            enabled: !isBusy,
            keyboardType: TextInputType.emailAddress,
            textInputAction: TextInputAction.next,
            validator: (value) {
              if (value?.trim().isEmpty ?? true) {
                return 'Enter your email.';
              }

              return null;
            },
          ),

          const SizedBox(height: 16),

          // Password
          CustomTextField(
            controller: passwordController,
            label: 'Password',
            hint: 'Enter your password',
            icon: Icons.lock_outline,
            enabled: !isBusy,
            obscureText: !showPassword,
            enableSuggestions: false,
            textInputAction: TextInputAction.done,
            onFieldSubmitted: (_) {
              if (!isBusy) onSubmit();
            },
            validator: (value) {
              if (value?.isEmpty ?? true) {
                return 'Enter your password.';
              }

              return null;
            },
            suffixIcon: IconButton(
              tooltip: showPassword
                  ? 'Hide password'
                  : 'Show password',
              onPressed: isBusy ? null : onTogglePassword,
              icon: Icon(
                showPassword
                    ? Icons.visibility_off_outlined
                    : Icons.visibility_outlined,
                size: 20,
              ),
            ),
          ),

          // Error message
          if (error != null) ...[
            const SizedBox(height: 16),

            Semantics(
              liveRegion: true,
              child: Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: colors.errorContainer,
                  borderRadius: BorderRadius.circular(10),
                ),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Icon(
                      Icons.error_outline,
                      size: 18,
                      color: colors.onErrorContainer,
                    ),

                    const SizedBox(width: 10),

                    Expanded(
                      child: CustomText(
                        text: error!,
                        color: colors.onErrorContainer,
                        fontSize: 13,
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ],

          const SizedBox(height: 24),

          // Sign-in button
          CustomButton(
            name: 'Sign in',
            onPressed: onSubmit,
            isLoading: isBusy,
          ),
        ],
      ),
    );
  }
}
