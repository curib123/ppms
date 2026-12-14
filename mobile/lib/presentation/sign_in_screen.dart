import 'package:flutter/material.dart';
import 'package:ppms_mobile/domain/session.dart';

import 'components/CustomTextField.dart';

class SignInScreen extends StatefulWidget {
  const SignInScreen({
    super.key,
    required this.server,
    required this.onSignIn,
    required this.validateServer,
  });

  final String server;
  final String? Function(String?) validateServer;

  final Future<void> Function(
      String server,
      String email,
      String password,
      ) onSignIn;

  @override
  State<SignInScreen> createState() => _SignInScreenState();
}

class _SignInScreenState extends State<SignInScreen> {
  final _form = GlobalKey<FormState>();

  late final _server = TextEditingController(
    text: widget.server,
  );

  final _email = TextEditingController();
  final _password = TextEditingController();

  bool _busy = false;
  bool _showPassword = false;
  String? _error;

  @override
  void dispose() {
    _server.dispose();
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_busy || !(_form.currentState?.validate() ?? false)) {
      return;
    }

    FocusScope.of(context).unfocus();

    setState(() {
      _error = null;
      _busy = true;
    });

    try {
      await widget.onSignIn(
        _server.text.trim(),
        _email.text.trim(),
        _password.text,
      );
    } on PpmsFailure catch (error) {
      if (mounted) {
        setState(() => _error = error.message);
      }
    } catch (_) {
      if (mounted) {
        setState(() {
          _error =
          'PPMS could not complete sign-in on this device.';
        });
      }
    } finally {
      if (mounted) {
        setState(() => _busy = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final error = _error;

    return Scaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.symmetric(
              horizontal: 24,
              vertical: 32,
            ),
            child: ConstrainedBox(
              constraints: const BoxConstraints(
                maxWidth: 420,
              ),
              child: Form(
                key: _form,
                child: Column(
                  crossAxisAlignment:
                  CrossAxisAlignment.stretch,
                  children: [
                    // Brand icon
                    Align(
                      alignment:
                      AlignmentDirectional.centerStart,
                      child: Container(
                        padding: const EdgeInsets.all(14),
                        decoration: BoxDecoration(
                          color: colors.primary,
                          borderRadius:
                          BorderRadius.circular(14),
                        ),
                        child: Icon(
                          Icons.fact_check_outlined,
                          color: colors.onPrimary,
                          size: 26,
                        ),
                      ),
                    ),

                    const SizedBox(height: 24),

                    // Heading
                    Text(
                      'PPMS Mobile',
                      style: theme.textTheme.headlineMedium
                          ?.copyWith(
                        fontWeight: FontWeight.bold,
                        letterSpacing: -0.8,
                      ),
                    ),

                    const SizedBox(height: 6),

                    Text(
                      'Sign in with your PPMS account.',
                      style: theme.textTheme.bodyMedium
                          ?.copyWith(
                        color: colors.onSurfaceVariant,
                      ),
                    ),

                    const SizedBox(height: 32),

                    // Server URL
                    CustomTextField(
                      controller: _server,
                      label: 'Server URL',
                      hint: 'https://your-ppms-server',
                      icon: Icons.dns_outlined,
                      enabled: !_busy,
                      keyboardType: TextInputType.url,
                      textInputAction: TextInputAction.next,
                      validator: widget.validateServer,
                    ),

                    const SizedBox(height: 16),

                    // Email
                    CustomTextField(
                      controller: _email,
                      label: 'Email',
                      hint: 'Enter your email',
                      icon: Icons.email_outlined,
                      enabled: !_busy,
                      keyboardType:
                      TextInputType.emailAddress,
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
                      controller: _password,
                      label: 'Password',
                      hint: 'Enter your password',
                      icon: Icons.lock_outline,
                      enabled: !_busy,
                      obscureText: !_showPassword,
                      enableSuggestions: false,
                      textInputAction: TextInputAction.done,
                      onFieldSubmitted: (_) => _submit(),
                      validator: (value) {
                        if (value?.isEmpty ?? true) {
                          return 'Enter your password.';
                        }

                        return null;
                      },
                      suffixIcon: IconButton(
                        tooltip: _showPassword
                            ? 'Hide password'
                            : 'Show password',
                        onPressed: _busy
                            ? null
                            : () {
                          setState(() {
                            _showPassword =
                            !_showPassword;
                          });
                        },
                        icon: Icon(
                          _showPassword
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
                            borderRadius:
                            BorderRadius.circular(10),
                          ),
                          child: Row(
                            crossAxisAlignment:
                            CrossAxisAlignment.start,
                            children: [
                              Icon(
                                Icons.error_outline,
                                size: 18,
                                color: colors.onErrorContainer,
                              ),
                              const SizedBox(width: 10),
                              Expanded(
                                child: Text(
                                  error,
                                  style: TextStyle(
                                    color: colors
                                        .onErrorContainer,
                                    fontSize: 13,
                                  ),
                                ),
                              ),
                            ],
                          ),
                        ),
                      ),
                    ],

                    const SizedBox(height: 24),

                    // Sign-in button
                    FilledButton(
                      onPressed: _busy ? null : _submit,
                      style: FilledButton.styleFrom(
                        minimumSize:
                        const Size.fromHeight(52),
                        shape: RoundedRectangleBorder(
                          borderRadius:
                          BorderRadius.circular(12),
                        ),
                      ),
                      child: _busy
                          ? SizedBox(
                        width: 20,
                        height: 20,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: colors.onSurfaceVariant,
                          semanticsLabel: 'Signing in',
                        ),
                      )
                          : const Text(
                        'Sign in',
                        style: TextStyle(
                          fontSize: 15,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}